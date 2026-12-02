<?php

namespace App\Modules\Payment\Services;

use App\Enums\OrderPaymentStatus;
use App\Enums\PaymentRefundStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class PaymentRefundService
{
    /**
     * Generate a unique refund number.
     */
    private function generateRefundNumber(): string
    {
        return 'REF-' . now()->format('YmdHis') . '-' . strtoupper(Str::random(8));
    }

    /**
     * Convert monetary value to minor units.
     */
    private function toMinorUnits(string|int|float $amount): int
    {
        $normalized = number_format((float) $amount, 2, '.', '');

        return (int) round((float) $normalized * 100);
    }

    /**
     * Create a refund request.
     */
    public function createRefund(
        Payment $payment,
        string|int|float $amount,
        ?string $reason = null
    ): PaymentRefund {
        return DB::transaction(function () use ($payment, $amount, $reason) {

            $payment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($payment->id);

            if (! is_numeric($amount) || $this->toMinorUnits($amount) <= 0) {
                throw ValidationException::withMessages([
                    'amount' => 'Refund amount must be greater than zero.',
                ]);
            }

            if (! in_array($payment->status, [
                PaymentStatus::PAID,
                PaymentStatus::PARTIALLY_REFUNDED,
            ], true)) {
                throw ValidationException::withMessages([
                    'payment' => 'Only paid payments can be refunded.',
                ]);
            }

            $transaction = PaymentTransaction::query()
                ->where('payment_id', $payment->id)
                ->whereIn('type', [
                    'payment',
                    'cod_collection',
                ])
                ->where('status', PaymentTransactionStatus::SUCCESS->value)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (! $transaction) {
                throw ValidationException::withMessages([
                    'payment' => 'No successful payment transaction was found.',
                ]);
            }

            // Include pending, processing, and successful refunds.
            $refundedAmount = PaymentRefund::query()
                ->where('payment_id', $payment->id)
                ->whereIn('status', [
                    PaymentRefundStatus::PENDING->value,
                    PaymentRefundStatus::PROCESSING->value,
                    PaymentRefundStatus::SUCCESS->value,
                ])
                ->sum('amount');

            $remainingAmount = $this->toMinorUnits($payment->amount)
                - $this->toMinorUnits($refundedAmount);

            $requestedAmount = $this->toMinorUnits($amount);

            if ($requestedAmount > $remainingAmount) {
                throw ValidationException::withMessages([
                    'amount' => 'Refund amount exceeds the remaining refundable amount.',
                ]);
            }

            return PaymentRefund::create([
                'payment_id' => $payment->id,
                'payment_transaction_id' => $transaction->id,
                'refund_number' => $this->generateRefundNumber(),
                'amount' => number_format($requestedAmount / 100, 2, '.', ''),
                'reason' => $reason,
                'status' => PaymentRefundStatus::PENDING,
            ]);
        });
    }

    /**
     * Process a successful refund confirmation.
     */
    public function processSuccessfulRefund(
        PaymentRefund $refund,
        ?string $providerRefundId = null,
        array $responsePayload = []
    ): PaymentRefund {
        return DB::transaction(function () use (
            $refund,
            $providerRefundId,
            $responsePayload
        ) {

            $refund = PaymentRefund::query()
                ->lockForUpdate()
                ->findOrFail($refund->id);

            $payment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($refund->payment_id);

            // Make repeated successful callbacks idempotent.
            if ($refund->status === PaymentRefundStatus::SUCCESS) {
                return $refund;
            }

            if (! in_array($refund->status, [
                PaymentRefundStatus::PENDING,
                PaymentRefundStatus::PROCESSING,
            ], true)) {
                throw ValidationException::withMessages([
                    'refund' => 'Only pending or processing refunds can be completed.',
                ]);
            }

            if (! in_array($payment->status, [
                PaymentStatus::PAID,
                PaymentStatus::PARTIALLY_REFUNDED,
            ], true)) {
                throw ValidationException::withMessages([
                    'payment' => 'Payment is not eligible for refund processing.',
                ]);
            }

            // Calculate total successful refunds, including this refund.
            $successfulRefundAmount = PaymentRefund::query()
                ->where('payment_id', $payment->id)
                ->where('status', PaymentRefundStatus::SUCCESS->value)
                ->sum('amount');

            $totalRefunded = $this->toMinorUnits($successfulRefundAmount)
                + $this->toMinorUnits($refund->amount);

            if ($totalRefunded > $this->toMinorUnits($payment->amount)) {
                throw ValidationException::withMessages([
                    'refund' => 'Total successful refunds cannot exceed the payment amount.',
                ]);
            }

            // Mark refund as successful.
            $refund->update([
                'provider_refund_id' => $providerRefundId,
                'response_payload' => $responsePayload,
                'status' => PaymentRefundStatus::SUCCESS,
                'processed_at' => now(),
            ]);

            // Determine the payment refund status.
            $paymentStatus = $totalRefunded >= $this->toMinorUnits($payment->amount)
                ? PaymentStatus::REFUNDED
                : PaymentStatus::PARTIALLY_REFUNDED;

            $payment->update([
                'status' => $paymentStatus,
            ]);

            // Synchronize related order payment statuses.
            if ($payment->order_group_id) {
                $orderGroup = $payment->orderGroup()
                    ->lockForUpdate()
                    ->firstOrFail();

                $orderGroup->update([
                    'payment_status' => $paymentStatus->value === PaymentStatus::REFUNDED->value
                        ? OrderPaymentStatus::REFUNDED
                        : OrderPaymentStatus::PARTIALLY_REFUNDED,
                ]);

                $orderGroup->orders()->update([
                    'payment_status' => $paymentStatus->value === PaymentStatus::REFUNDED->value
                        ? OrderPaymentStatus::REFUNDED->value
                        : OrderPaymentStatus::PARTIALLY_REFUNDED->value,
                ]);
            } elseif ($payment->order_id) {
                $order = $payment->order()
                    ->lockForUpdate()
                    ->firstOrFail();

                $order->update([
                    'payment_status' => $paymentStatus->value === PaymentStatus::REFUNDED->value
                        ? OrderPaymentStatus::REFUNDED
                        : OrderPaymentStatus::PARTIALLY_REFUNDED,
                ]);

                // Synchronize OrderGroup payment status for COD refunds.
                $orderGroup = $order->orderGroup()
                    ->lockForUpdate()
                    ->firstOrFail();

                $allOrdersRefunded = $orderGroup->orders()
                    ->where(
                        'payment_status',
                        '!=',
                        OrderPaymentStatus::REFUNDED->value
                    )
                    ->doesntExist();

                $orderGroup->update([
                    'payment_status' => $allOrdersRefunded
                        ? OrderPaymentStatus::REFUNDED
                        : OrderPaymentStatus::PARTIALLY_REFUNDED,
                ]);
            }

            return $refund->fresh();
        });
    }

    /**
     * Process a failed refund confirmation.
     */
    public function processFailedRefund(
        PaymentRefund $refund,
        ?string $providerRefundId = null,
        array $responsePayload = []
    ): PaymentRefund {
        return DB::transaction(function () use (
            $refund,
            $providerRefundId,
            $responsePayload
        ) {
            $refund = PaymentRefund::query()
                ->lockForUpdate()
                ->findOrFail($refund->id);

            $payment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($refund->payment_id);

            // Make repeated failed callbacks idempotent.
            if ($refund->status === PaymentRefundStatus::FAILED) {
                return $refund;
            }

            if (! in_array($refund->status, [
                PaymentRefundStatus::PENDING,
                PaymentRefundStatus::PROCESSING,
            ], true)) {
                throw ValidationException::withMessages([
                    'refund' => 'Only pending or processing refunds can fail.',
                ]);
            }

            if (! in_array($payment->status, [
                PaymentStatus::PAID,
                PaymentStatus::PARTIALLY_REFUNDED,
            ], true)) {
                throw ValidationException::withMessages([
                    'payment' => 'Payment is not eligible for refund processing.',
                ]);
            }

            $refund->update([
                'provider_refund_id' => $providerRefundId,
                'response_payload' => $responsePayload,
                'status' => PaymentRefundStatus::FAILED,
                'processed_at' => now(),
            ]);

            // Payment status remains unchanged.
            // Failed refunds no longer reserve refundable balance.

            return $refund->fresh();
        });
    }

    /**
     * Process a cancelled refund request.
     */
    public function processCancelledRefund(
        PaymentRefund $refund,
        array $responsePayload = []
    ): PaymentRefund {
        return DB::transaction(function () use (
            $refund,
            $responsePayload
        ) {
            $refund = PaymentRefund::query()
                ->lockForUpdate()
                ->findOrFail($refund->id);

            $payment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($refund->payment_id);

            // Make repeated cancellation callbacks idempotent.
            if ($refund->status === PaymentRefundStatus::CANCELLED) {
                return $refund;
            }

            if (! in_array($refund->status, [
                PaymentRefundStatus::PENDING,
                PaymentRefundStatus::PROCESSING,
            ], true)) {
                throw ValidationException::withMessages([
                    'refund' => 'Only pending or processing refunds can be cancelled.',
                ]);
            }

            if (! in_array($payment->status, [
                PaymentStatus::PAID,
                PaymentStatus::PARTIALLY_REFUNDED,
            ], true)) {
                throw ValidationException::withMessages([
                    'payment' => 'Payment is not eligible for refund cancellation.',
                ]);
            }

            $refund->update([
                'response_payload' => $responsePayload,
                'status' => PaymentRefundStatus::CANCELLED,
                'processed_at' => now(),
            ]);

            // Payment status remains unchanged.
            // Cancelled refunds no longer reserve refundable balance.

            return $refund->fresh();
        });
    }

    /**
     * Mark a refund as being processed by the payment provider.
     */
    public function processProcessingRefund(
        PaymentRefund $refund,
        ?string $providerRefundId = null,
        array $responsePayload = []
    ): PaymentRefund {
        return DB::transaction(function () use (
            $refund,
            $providerRefundId,
            $responsePayload
        ) {
            $refund = PaymentRefund::query()
                ->lockForUpdate()
                ->findOrFail($refund->id);

            $payment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($refund->payment_id);

            // Make repeated processing callbacks idempotent.
            if ($refund->status === PaymentRefundStatus::PROCESSING) {
                return $refund;
            }

            if ($refund->status !== PaymentRefundStatus::PENDING) {
                throw ValidationException::withMessages([
                    'refund' => 'Only pending refunds can be moved to processing.',
                ]);
            }

            if (! in_array($payment->status, [
                PaymentStatus::PAID,
                PaymentStatus::PARTIALLY_REFUNDED,
            ], true)) {
                throw ValidationException::withMessages([
                    'payment' => 'Payment is not eligible for refund processing.',
                ]);
            }

            $refund->update([
                'provider_refund_id' => $providerRefundId,
                'response_payload' => $responsePayload,
                'status' => PaymentRefundStatus::PROCESSING,
            ]);

            // Keep the reserved refundable amount until the final result.
            // Payment status remains unchanged.

            return $refund->fresh();
        });
    }
}
