<?php

namespace App\Modules\Payment\Services;

use App\Enums\OrderPaymentStatus;
use App\Enums\PaymentRefundStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentRefund;
use App\Models\PaymentTransaction;
use App\Modules\Returns\Services\DisputeService;
use App\Modules\Returns\Services\ReturnService;
use App\Modules\Settlement\Services\SettlementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PaymentRefundService
{
    public function __construct(
        private readonly SettlementService $settlements,
        private readonly ReturnService $returns,
        private readonly DisputeService $disputes
    ) {}

    /**
     * Generate a unique refund number.
     */
    private function generateRefundNumber(): string
    {
        return 'REF-'.now()->format('YmdHis').'-'.strtoupper(Str::random(8));
    }

    /**
     * Convert monetary value to minor units.
     */
    private function toMinorUnits(string|int|float $amount): int
    {
        $normalized = trim((string) $amount);
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $normalized)) {
            throw ValidationException::withMessages([
                'amount' => 'Refund amount format is invalid.',
            ]);
        }

        [$whole, $fraction] = array_pad(explode('.', $normalized, 2), 2, '0');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    /**
     * Create a refund request.
     */
    public function createRefund(
        Payment $payment,
        string|int|float $amount,
        ?string $reason = null,
        ?string $idempotencyKey = null
    ): PaymentRefund {
        return DB::transaction(function () use ($payment, $amount, $reason, $idempotencyKey) {

            $payment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($payment->id);

            if ($this->toMinorUnits($amount) <= 0) {
                throw ValidationException::withMessages([
                    'amount' => 'Refund amount must be greater than zero.',
                ]);
            }

            $requestHash = hash('sha256', json_encode([
                'payment_id' => $payment->id,
                'amount_minor' => $this->toMinorUnits($amount),
                'reason' => $reason,
            ], JSON_THROW_ON_ERROR));
            if ($idempotencyKey !== null) {
                $existing = PaymentRefund::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();
                if ($existing !== null) {
                    if (! hash_equals((string) $existing->request_hash, $requestHash)) {
                        abort(409, 'This idempotency key was already used with a different refund request.');
                    }

                    return $existing;
                }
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
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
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

            [$refund, $payment] = $this->lockRefundAndPayment($refund);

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

            if (! $refund->orderAllocations()->exists()) {
                $payment->loadMissing('paymentMethod');
                PaymentEvent::query()->create([
                    'provider' => $payment->paymentMethod?->provider ?? 'unknown',
                    'event_type' => 'refund_settlement_allocation_missing',
                    'payment_id' => $payment->id,
                    'payment_transaction_id' => $refund->payment_transaction_id,
                    'previous_status' => PaymentRefundStatus::PENDING->value,
                    'new_status' => PaymentRefundStatus::SUCCESS->value,
                    'processing_status' => 'requires_reconciliation',
                    'error_code' => 'seller_refund_allocation_missing',
                    'details' => ['refund_id' => $refund->id],
                    'processed_at' => now(),
                ]);
            }
            $this->settlements->applySuccessfulRefund($refund);
            $this->returns->completeAfterRefund((int) $refund->id);
            $this->disputes->completeAfterRefund((int) $refund->id);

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

            return $refund->fresh(['orderAllocations']);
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
            [$refund, $payment] = $this->lockRefundAndPayment($refund);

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

    public function processReversedRefund(
        PaymentRefund $refund,
        ?string $providerRefundId = null,
        array $responsePayload = []
    ): PaymentRefund {
        return DB::transaction(function () use ($refund, $providerRefundId, $responsePayload): PaymentRefund {
            [$refund, $payment] = $this->lockRefundAndPayment($refund);
            if ($refund->status === PaymentRefundStatus::REVERSED) {
                return $refund;
            }
            if ($refund->status !== PaymentRefundStatus::SUCCESS) {
                throw ValidationException::withMessages([
                    'refund' => 'Only successful refunds can be reversed by a provider event.',
                ]);
            }

            $this->settlements->reverseSuccessfulRefund($refund);
            $refund->update([
                'status' => PaymentRefundStatus::REVERSED,
                'provider_refund_id' => $providerRefundId ?? $refund->provider_refund_id,
                'response_payload' => $responsePayload,
                'processed_at' => now(),
            ]);

            $successfulRefundAmount = PaymentRefund::query()
                ->where('payment_id', $payment->id)
                ->where('status', PaymentRefundStatus::SUCCESS->value)
                ->sum('amount');
            $refundedMinor = $this->toMinorUnits($successfulRefundAmount);
            $paymentStatus = match (true) {
                $refundedMinor === 0 => PaymentStatus::PAID,
                $refundedMinor >= $this->toMinorUnits($payment->amount) => PaymentStatus::REFUNDED,
                default => PaymentStatus::PARTIALLY_REFUNDED,
            };
            $payment->update(['status' => $paymentStatus]);

            $orderPaymentStatus = match ($paymentStatus) {
                PaymentStatus::PAID => OrderPaymentStatus::PAID,
                PaymentStatus::REFUNDED => OrderPaymentStatus::REFUNDED,
                default => OrderPaymentStatus::PARTIALLY_REFUNDED,
            };
            if ($payment->order_group_id !== null) {
                $group = $payment->orderGroup()->lockForUpdate()->firstOrFail();
                $group->update(['payment_status' => $orderPaymentStatus]);
                $group->orders()->update(['payment_status' => $orderPaymentStatus->value]);
            } elseif ($payment->order_id !== null) {
                $order = $payment->order()->lockForUpdate()->firstOrFail();
                $order->update(['payment_status' => $orderPaymentStatus]);
                $group = $order->orderGroup()->lockForUpdate()->firstOrFail();
                $allRefunded = $group->orders()
                    ->where('payment_status', '!=', OrderPaymentStatus::REFUNDED->value)
                    ->doesntExist();
                $group->update([
                    'payment_status' => $allRefunded
                        ? OrderPaymentStatus::REFUNDED
                        : OrderPaymentStatus::PARTIALLY_REFUNDED,
                ]);
            }

            return $refund->fresh(['orderAllocations']);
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
            [$refund, $payment] = $this->lockRefundAndPayment($refund);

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
            [$refund, $payment] = $this->lockRefundAndPayment($refund);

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

    /**
     * Lock in payment-before-refund order to serialize amount reservations.
     *
     * @return array{0: PaymentRefund, 1: Payment}
     */
    private function lockRefundAndPayment(PaymentRefund $refund): array
    {
        $paymentId = PaymentRefund::query()
            ->whereKey($refund->id)
            ->value('payment_id');
        $payment = Payment::query()
            ->lockForUpdate()
            ->findOrFail($paymentId);
        $refund = PaymentRefund::query()
            ->lockForUpdate()
            ->findOrFail($refund->id);

        if ((int) $refund->payment_id !== (int) $payment->id) {
            abort(409, 'Refund payment reference changed unexpectedly.');
        }

        return [$refund, $payment];
    }
}
