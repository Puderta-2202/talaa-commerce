<?php

namespace App\Modules\Payment\Services;

use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentRefundStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentMethod;
use App\Models\PaymentReconciliation;
use App\Models\PaymentRefund;
use App\Models\PaymentRefundOrderAllocation;
use App\Models\PaymentTransaction;
use App\Modules\Payment\Gateways\PaymentGatewayRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class PaymentLifecycleService
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly PaymentGatewayRegistry $gateways,
        private readonly PaymentRefundService $refunds
    ) {}

    public function initiate(
        int $userId,
        int $orderGroupId,
        int $paymentMethodId,
        string $idempotencyKey
    ): array {
        $requestHash = hash('sha256', json_encode([
            'order_group_id' => $orderGroupId,
            'payment_method_id' => $paymentMethodId,
        ], JSON_THROW_ON_ERROR));

        $replayedTransaction = PaymentTransaction::query()
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($replayedTransaction !== null) {
            if (! hash_equals((string) $replayedTransaction->request_hash, $requestHash)) {
                abort(409, 'This idempotency key was already used with a different request.');
            }

            return [
                'payment' => $replayedTransaction->payment()->with(['paymentMethod', 'orderGroup'])->firstOrFail(),
                'transaction' => $replayedTransaction,
                'replayed' => true,
                'public_data' => $replayedTransaction->response_payload['public_data'] ?? [],
            ];
        }

        $method = PaymentMethod::query()->findOrFail($paymentMethodId);
        $adapter = $this->gateways->forProvider($method->provider);
        $adapterProvider = strtolower($adapter->provider());

        try {
            $result = DB::transaction(function () use (
                $userId,
                $orderGroupId,
                $paymentMethodId,
                $idempotencyKey,
                $requestHash,
                $adapterProvider
            ): array {
                $existingTransaction = PaymentTransaction::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingTransaction !== null) {
                    if (! hash_equals((string) $existingTransaction->request_hash, $requestHash)) {
                        abort(409, 'This idempotency key was already used with a different request.');
                    }

                    return [
                        'payment' => $existingTransaction->payment()->with('paymentMethod')->firstOrFail(),
                        'transaction' => $existingTransaction,
                        'replayed' => true,
                    ];
                }

                $group = OrderGroup::query()
                    ->where('user_id', $userId)
                    ->lockForUpdate()
                    ->findOrFail($orderGroupId);

                $existingTransaction = PaymentTransaction::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();
                if ($existingTransaction !== null) {
                    if (! hash_equals((string) $existingTransaction->request_hash, $requestHash)) {
                        abort(409, 'This idempotency key was already used with a different request.');
                    }

                    return [
                        'payment' => $existingTransaction->payment()->with('paymentMethod')->firstOrFail(),
                        'transaction' => $existingTransaction,
                        'replayed' => true,
                    ];
                }

                $method = PaymentMethod::query()
                    ->lockForUpdate()
                    ->findOrFail($paymentMethodId);

                if (! $method->is_active || $method->provider === null) {
                    throw ValidationException::withMessages([
                        'payment_method_id' => 'The selected method is not an active configured gateway.',
                    ]);
                }
                if (strtolower($method->provider) !== $adapterProvider) {
                    throw ValidationException::withMessages([
                        'payment_method_id' => 'The payment provider changed during initiation; retry with a new request.',
                    ]);
                }

                if ($group->pricing_status !== 'finalized'
                    || $group->grand_total === null
                    || (float) $group->grand_total <= 0) {
                    throw ValidationException::withMessages([
                        'order_group' => 'A finalized positive payment total is required.',
                    ]);
                }

                if ($group->status === OrderStatus::CANCELLED) {
                    throw ValidationException::withMessages([
                        'order_group' => 'A cancelled checkout cannot be paid.',
                    ]);
                }

                $orders = $group->orders()->orderBy('id')->lockForUpdate()->get();
                if ($orders->isEmpty() || $orders->contains(
                    fn (Order $order): bool => $order->status === OrderStatus::CANCELLED
                )) {
                    throw ValidationException::withMessages([
                        'order_group' => 'The checkout contains no payable orders or a cancelled order.',
                    ]);
                }

                $payment = Payment::query()
                    ->where('order_group_id', $group->id)
                    ->lockForUpdate()
                    ->first();

                if ($payment === null) {
                    $payment = $this->payments->createPaymentForOrderGroup($group, $method);
                } elseif ($payment->payment_method_id !== $method->id
                    || ! in_array($payment->status, [
                        PaymentStatus::PENDING,
                        PaymentStatus::FAILED,
                    ], true)) {
                    throw ValidationException::withMessages([
                        'payment' => 'This checkout already has an active or completed payment.',
                    ]);
                }

                $transaction = $this->payments->createPendingTransaction(
                    $payment,
                    ['source' => 'customer_api', 'payment_method' => $method->code],
                    60,
                    $idempotencyKey,
                    $requestHash
                );

                return ['payment' => $payment->fresh(), 'transaction' => $transaction, 'replayed' => false];
            });
        } catch (QueryException $exception) {
            $concurrentTransaction = PaymentTransaction::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($concurrentTransaction === null) {
                throw $exception;
            }
            if (! hash_equals((string) $concurrentTransaction->request_hash, $requestHash)) {
                abort(409, 'This idempotency key was already used with a different request.');
            }

            return [
                'payment' => $concurrentTransaction->payment()->with(['paymentMethod', 'orderGroup'])->firstOrFail(),
                'transaction' => $concurrentTransaction,
                'replayed' => true,
                'public_data' => $concurrentTransaction->response_payload['public_data'] ?? [],
            ];
        }

        if ($result['replayed']) {
            return $result + [
                'public_data' => $result['transaction']->response_payload['public_data'] ?? [],
            ];
        }

        try {
            $gatewayResponse = $adapter->createPayment(
                $result['payment'],
                $result['transaction'],
                $idempotencyKey
            );

            if (
                empty($gatewayResponse['provider_transaction_id'])
                || ! in_array($gatewayResponse['status'] ?? null, ['pending', 'processing'], true)
            ) {
                throw new ServiceUnavailableHttpException(
                    null,
                    'Gateway did not return a valid pending payment reference.'
                );
            }

            return DB::transaction(function () use ($result, $gatewayResponse): array {
                $payment = Payment::query()->lockForUpdate()->findOrFail($result['payment']->id);
                $transaction = PaymentTransaction::query()
                    ->lockForUpdate()
                    ->findOrFail($result['transaction']->id);

                if ($payment->status !== PaymentStatus::PENDING
                    || $transaction->status !== PaymentTransactionStatus::PENDING) {
                    throw ValidationException::withMessages([
                        'payment' => 'Payment state changed while gateway initiation was in progress.',
                    ]);
                }

                $transaction->update([
                    'provider_transaction_id' => $gatewayResponse['provider_transaction_id'],
                    'status' => PaymentTransactionStatus::PROCESSING,
                    'response_payload' => [
                        'public_data' => $gatewayResponse['public_data'] ?? [],
                    ],
                ]);
                $payment->update([
                    'status' => PaymentStatus::PROCESSING,
                    'expires_at' => isset($gatewayResponse['expires_at'])
                        ? $gatewayResponse['expires_at']
                        : $payment->expires_at,
                ]);
                $this->syncGroupStatus($payment, OrderPaymentStatus::PROCESSING);

                return [
                    'payment' => $payment->fresh(['paymentMethod', 'orderGroup']),
                    'transaction' => $transaction->fresh(),
                    'public_data' => $gatewayResponse['public_data'] ?? [],
                    'replayed' => false,
                ];
            });
        } catch (\Throwable) {
            DB::transaction(function () use ($result): void {
                $payment = Payment::query()->lockForUpdate()->findOrFail($result['payment']->id);
                $transaction = PaymentTransaction::query()->lockForUpdate()->findOrFail($result['transaction']->id);
                if ($transaction->status === PaymentTransactionStatus::PENDING) {
                    $transaction->update([
                        'status' => PaymentTransactionStatus::PROCESSING,
                    ]);
                    $payment->update(['status' => PaymentStatus::PROCESSING]);
                    $this->syncGroupStatus($payment, OrderPaymentStatus::PROCESSING);
                    PaymentEvent::query()->create([
                        'provider' => $payment->paymentMethod->provider,
                        'event_type' => 'payment_initiation_uncertain',
                        'payment_id' => $payment->id,
                        'payment_transaction_id' => $transaction->id,
                        'previous_status' => PaymentStatus::PENDING->value,
                        'new_status' => PaymentStatus::PROCESSING->value,
                        'processing_status' => 'requires_reconciliation',
                        'error_code' => 'gateway_initiation_outcome_unknown',
                        'details' => ['transaction_number' => $transaction->transaction_number],
                        'processed_at' => now(),
                    ]);
                }
            });

            throw new ServiceUnavailableHttpException(
                null,
                'Gateway initiation did not return a confirmed result; payment remains processing and requires reconciliation.'
            );
        }
    }

    public function handleWebhook(string $provider, Request $request): PaymentEvent
    {
        $adapter = $this->gateways->forProvider($provider);
        $payloadHash = hash('sha256', $request->getContent());

        if (! $adapter->verifyWebhook($request)) {
            PaymentEvent::query()->create([
                'provider' => $provider,
                'event_type' => 'invalid_signature',
                'payload_hash' => $payloadHash,
                'signature_valid' => false,
                'processing_status' => 'rejected',
                'error_code' => 'invalid_signature',
                'processed_at' => now(),
            ]);

            throw new HttpException(401, 'Invalid webhook signature.');
        }

        $event = $adapter->parseWebhook($request);
        $isRefundEvent = str_starts_with(strtolower((string) ($event['event_type'] ?? '')), 'refund.');
        $requiredFields = $isRefundEvent
            ? ['event_id', 'event_type', 'occurred_at', 'status', 'amount', 'currency', 'refund_number', 'provider_refund_id']
            : ['event_id', 'event_type', 'occurred_at', 'status', 'amount', 'currency', 'payment_number', 'provider_transaction_id'];
        $missingFields = array_diff($requiredFields, array_keys($event));
        $emptyFields = array_filter(
            $requiredFields,
            fn (string $field): bool => ! isset($event[$field])
                || (is_string($event[$field]) && trim($event[$field]) === '')
        );
        if ($missingFields !== [] || $emptyFields !== []) {
            return PaymentEvent::query()->create([
                'provider' => $provider,
                'event_id' => empty($event['event_id']) ? null : $event['event_id'],
                'event_type' => $event['event_type'] ?? 'invalid_event',
                'payload_hash' => $payloadHash,
                'signature_valid' => true,
                'processing_status' => 'rejected',
                'error_code' => 'malformed_event',
                'processed_at' => now(),
            ]);
        }

        $existing = PaymentEvent::query()
            ->where('provider', $provider)
            ->where('event_id', $event['event_id'])
            ->first();
        if ($existing !== null) {
            if (! hash_equals((string) $existing->payload_hash, $payloadHash)) {
                return $this->recordEventIdCollision($provider, $event, $payloadHash);
            }

            return $existing;
        }

        try {
            $occurredAt = now()->parse($event['occurred_at']);
        } catch (\Throwable) {
            $occurredAt = null;
        }
        if ($occurredAt === null || $occurredAt->lt(now()->subMinutes(10)) || $occurredAt->gt(now()->addMinutes(2))) {
            return PaymentEvent::query()->create([
                'provider' => $provider,
                'event_id' => $event['event_id'],
                'event_type' => $event['event_type'],
                'payload_hash' => $payloadHash,
                'signature_valid' => true,
                'processing_status' => 'rejected',
                'error_code' => 'timestamp_outside_replay_window',
                'occurred_at' => $occurredAt,
                'processed_at' => now(),
            ]);
        }

        if ($isRefundEvent) {
            return $this->handleRefundWebhook($provider, $event, $occurredAt, $payloadHash);
        }

        try {
            return DB::transaction(function () use ($provider, $event, $occurredAt, $payloadHash): PaymentEvent {
                $payment = Payment::query()
                    ->where('payment_number', $event['payment_number'])
                    ->first();
                if ($payment === null) {
                    return PaymentEvent::query()->create([
                        'provider' => $provider,
                        'event_id' => $event['event_id'],
                        'event_type' => $event['event_type'],
                        'payload_hash' => $payloadHash,
                        'signature_valid' => true,
                        'processing_status' => 'rejected',
                        'error_code' => 'payment_not_found',
                        'occurred_at' => $occurredAt,
                        'processed_at' => now(),
                    ]);
                }

                if ($payment->order_group_id !== null) {
                    OrderGroup::query()
                        ->lockForUpdate()
                        ->findOrFail($payment->order_group_id);
                }
                $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

                $method = PaymentMethod::query()->findOrFail($payment->payment_method_id);
                if (strtolower((string) $method->provider) !== strtolower($provider)) {
                    return PaymentEvent::query()->create([
                        'provider' => $provider,
                        'event_id' => $event['event_id'],
                        'event_type' => $event['event_type'],
                        'payment_id' => $payment->id,
                        'payload_hash' => $payloadHash,
                        'signature_valid' => true,
                        'processing_status' => 'rejected',
                        'error_code' => 'provider_mismatch',
                        'occurred_at' => $occurredAt,
                        'processed_at' => now(),
                    ]);
                }

                $transaction = PaymentTransaction::query()
                    ->where('payment_id', $payment->id)
                    ->where('provider_transaction_id', $event['provider_transaction_id'])
                    ->lockForUpdate()
                    ->first();
                if ($transaction === null) {
                    return PaymentEvent::query()->create([
                        'provider' => $provider,
                        'event_id' => $event['event_id'],
                        'event_type' => $event['event_type'],
                        'payment_id' => $payment->id,
                        'payload_hash' => $payloadHash,
                        'signature_valid' => true,
                        'processing_status' => 'rejected',
                        'error_code' => 'transaction_not_found',
                        'occurred_at' => $occurredAt,
                        'processed_at' => now(),
                    ]);
                }

                $paymentEvent = PaymentEvent::query()->create([
                    'provider' => $provider,
                    'event_id' => $event['event_id'],
                    'event_type' => $event['event_type'],
                    'payment_id' => $payment->id,
                    'payment_transaction_id' => $transaction->id,
                    'previous_status' => $payment->status->value,
                    'payload_hash' => $payloadHash,
                    'signature_valid' => true,
                    'processing_status' => 'processing',
                    'occurred_at' => $occurredAt,
                ]);

                if ($this->toMinorUnits($event['amount']) !== $this->toMinorUnits($payment->amount)
                    || strtoupper($event['currency']) !== strtoupper($payment->currency)) {
                    $paymentEvent->update([
                        'processing_status' => 'rejected',
                        'error_code' => 'amount_or_currency_mismatch',
                        'processed_at' => now(),
                    ]);

                    return $paymentEvent;
                }

                if (! in_array($event['status'], ['paid', 'failed', 'expired', 'cancelled'], true)) {
                    $paymentEvent->update([
                        'processing_status' => 'rejected',
                        'error_code' => 'unsupported_status',
                        'processed_at' => now(),
                    ]);

                    return $paymentEvent;
                }

                if (! in_array($payment->status, [
                    PaymentStatus::PENDING,
                    PaymentStatus::PROCESSING,
                ], true) || ! in_array($transaction->status, [
                    PaymentTransactionStatus::PENDING,
                    PaymentTransactionStatus::PROCESSING,
                ], true)) {
                    $paymentEvent->update([
                        'processing_status' => 'rejected',
                        'error_code' => 'invalid_status_transition',
                        'processed_at' => now(),
                    ]);

                    return $paymentEvent;
                }

                if ($event['status'] === 'expired'
                    && ($payment->expires_at === null || $payment->expires_at->isFuture())) {
                    $paymentEvent->update([
                        'processing_status' => 'rejected',
                        'error_code' => 'payment_not_expired',
                        'processed_at' => now(),
                    ]);

                    return $paymentEvent;
                }

                if ($event['status'] === 'paid') {
                    $this->payments->processSuccessfulPayment(
                        $payment,
                        $transaction,
                        $event['amount'],
                        $event['currency'],
                        $event['provider_transaction_id']
                    );
                } elseif ($event['status'] === 'failed') {
                    $this->payments->processFailedPayment($payment, $transaction);
                } elseif ($event['status'] === 'expired') {
                    $this->payments->processExpiredPayment($payment, $transaction);
                } else {
                    $this->payments->processCancelledPayment($payment, $transaction);
                }

                $paymentEvent->update([
                    'new_status' => Payment::query()->findOrFail($payment->id)->status->value,
                    'processing_status' => 'processed',
                    'processed_at' => now(),
                ]);

                return $paymentEvent->fresh();
            });
        } catch (QueryException $exception) {
            if ($existing = PaymentEvent::query()
                ->where('provider', $provider)
                ->where('event_id', $event['event_id'])
                ->first()) {
                if (! hash_equals((string) $existing->payload_hash, $payloadHash)) {
                    return $this->recordEventIdCollision($provider, $event, $payloadHash);
                }

                return $existing;
            }

            throw $exception;
        }
    }

    public function initiateRefund(int $refundId, string $idempotencyKey): array
    {
        $refund = PaymentRefund::query()->findOrFail($refundId);
        abort_unless(
            PaymentRefundOrderAllocation::query()->where('payment_refund_id', $refundId)->exists(),
            422,
            'Refund order allocations are required before provider initiation.'
        );
        $payment = Payment::query()->findOrFail($refund->payment_id);
        $payment->loadMissing('paymentMethod');
        $adapter = $this->gateways->forProvider($payment->paymentMethod->provider);
        $requestHash = hash('sha256', json_encode(['refund_id' => $refundId], JSON_THROW_ON_ERROR));

        $refund = DB::transaction(function () use ($refundId, $idempotencyKey, $requestHash): PaymentRefund {
            $paymentId = PaymentRefund::query()->whereKey($refundId)->value('payment_id');
            Payment::query()->lockForUpdate()->findOrFail($paymentId);
            $refund = PaymentRefund::query()->lockForUpdate()->findOrFail($refundId);

            if ($refund->provider_idempotency_key !== null) {
                if ($refund->provider_idempotency_key !== $idempotencyKey
                    || ! hash_equals((string) $refund->provider_request_hash, $requestHash)) {
                    abort(409, 'This refund already has a different initiation key.');
                }

                if ($refund->status !== PaymentRefundStatus::PENDING) {
                    return $refund;
                }
            } elseif ($refund->status !== PaymentRefundStatus::PENDING) {
                throw ValidationException::withMessages([
                    'refund' => 'Only pending refunds can be initiated.',
                ]);
            } else {
                $refund->update([
                    'provider_idempotency_key' => $idempotencyKey,
                    'provider_request_hash' => $requestHash,
                ]);
            }

            return $refund;
        });

        if ($refund->status !== PaymentRefundStatus::PENDING) {
            return ['refund' => $refund, 'replayed' => true];
        }

        try {
            $gatewayResponse = $adapter->refundPayment($refund, $idempotencyKey);
        } catch (\Throwable) {
            PaymentEvent::query()->create([
                'provider' => $payment->paymentMethod->provider,
                'event_type' => 'refund_initiation_uncertain',
                'payment_id' => $payment->id,
                'payment_transaction_id' => $refund->payment_transaction_id,
                'previous_status' => PaymentRefundStatus::PENDING->value,
                'processing_status' => 'requires_reconciliation',
                'error_code' => 'gateway_refund_outcome_unknown',
                'details' => ['refund_id' => $refund->id],
                'processed_at' => now(),
            ]);

            throw new ServiceUnavailableHttpException(
                null,
                'Gateway refund initiation outcome is uncertain; retry with the same idempotency key.'
            );
        }

        if (! in_array($gatewayResponse['status'] ?? null, ['pending', 'processing'], true)) {
            throw new ServiceUnavailableHttpException(
                null,
                'Refund remains pending until a verified provider event confirms its result.'
            );
        }

        $refund = $this->refunds->processProcessingRefund(
            $refund,
            $gatewayResponse['provider_refund_id'] ?? null,
            ['provider' => $payment->paymentMethod->provider]
        );
        PaymentEvent::query()->create([
            'provider' => $payment->paymentMethod->provider,
            'event_type' => 'refund_initiation_accepted',
            'payment_id' => $payment->id,
            'payment_transaction_id' => $refund->payment_transaction_id,
            'previous_status' => PaymentRefundStatus::PENDING->value,
            'new_status' => PaymentRefundStatus::PROCESSING->value,
            'processing_status' => 'processed',
            'details' => ['refund_id' => $refund->id],
            'processed_at' => now(),
        ]);

        return ['refund' => $refund, 'replayed' => false];
    }

    public function requestCancellation(int $userId, int $paymentId): array
    {
        $payment = Payment::query()
            ->whereHas('orderGroup', fn ($query) => $query->where('user_id', $userId))
            ->with('paymentMethod')
            ->findOrFail($paymentId);
        if (! in_array($payment->status, [PaymentStatus::PENDING, PaymentStatus::PROCESSING], true)) {
            throw ValidationException::withMessages([
                'payment' => 'Only pending payments can request cancellation.',
            ]);
        }

        $transaction = $payment->transactions()
            ->whereIn('type', ['payment', 'cancel'])
            ->whereIn('status', [
                PaymentTransactionStatus::PENDING->value,
                PaymentTransactionStatus::PROCESSING->value,
            ])
            ->latest('id')
            ->firstOrFail();
        $adapter = $this->gateways->forProvider($payment->paymentMethod->provider);
        $response = $adapter->cancelPayment($transaction);

        if (! in_array($response['status'] ?? null, ['accepted', 'pending', 'processing', 'cancelled'], true)) {
            throw new ServiceUnavailableHttpException(null, 'Gateway did not accept the cancellation request.');
        }

        PaymentEvent::query()->create([
            'provider' => $payment->paymentMethod->provider,
            'event_type' => 'cancel_requested',
            'payment_id' => $payment->id,
            'payment_transaction_id' => $transaction->id,
            'previous_status' => $payment->status->value,
            'processing_status' => 'processed',
            'details' => ['source' => 'customer_api'],
            'processed_at' => now(),
        ]);

        return [
            'payment' => $payment,
            'cancellation_status' => 'requested',
        ];
    }

    private function handleRefundWebhook(
        string $provider,
        array $event,
        Carbon $occurredAt,
        string $payloadHash
    ): PaymentEvent {
        return DB::transaction(function () use ($provider, $event, $occurredAt, $payloadHash): PaymentEvent {
            $refund = PaymentRefund::query()
                ->where('refund_number', $event['refund_number'] ?? '')
                ->first();

            if ($refund === null) {
                return PaymentEvent::query()->create([
                    'provider' => $provider,
                    'event_id' => $event['event_id'],
                    'event_type' => $event['event_type'],
                    'payload_hash' => $payloadHash,
                    'signature_valid' => true,
                    'processing_status' => 'rejected',
                    'error_code' => 'refund_not_found',
                    'occurred_at' => $occurredAt,
                    'processed_at' => now(),
                ]);
            }

            $payment = Payment::query()->lockForUpdate()->findOrFail($refund->payment_id);
            $refund = PaymentRefund::query()->lockForUpdate()->findOrFail($refund->id);
            $method = PaymentMethod::query()->findOrFail($payment->payment_method_id);
            $paymentEvent = PaymentEvent::query()->create([
                'provider' => $provider,
                'event_id' => $event['event_id'],
                'event_type' => $event['event_type'],
                'payment_id' => $payment->id,
                'payment_transaction_id' => $refund->payment_transaction_id,
                'previous_status' => $refund->status->value,
                'payload_hash' => $payloadHash,
                'signature_valid' => true,
                'processing_status' => 'processing',
                'details' => ['refund_id' => $refund->id],
                'occurred_at' => $occurredAt,
            ]);

            $valid = strtolower((string) $method->provider) === strtolower($provider)
                && $this->toMinorUnits($event['amount'] ?? '') === $this->toMinorUnits($refund->amount)
                && strtoupper((string) ($event['currency'] ?? '')) === strtoupper($payment->currency)
                && (empty($refund->provider_refund_id)
                    || hash_equals((string) $refund->provider_refund_id, (string) ($event['provider_refund_id'] ?? '')));
            if (! $valid) {
                $paymentEvent->update([
                    'processing_status' => 'rejected',
                    'error_code' => 'refund_reference_amount_or_currency_mismatch',
                    'processed_at' => now(),
                ]);

                return $paymentEvent;
            }

            $refund = match ($event['status'] ?? '') {
                'succeeded', 'success', 'refunded' => $this->refunds->processSuccessfulRefund(
                    $refund,
                    $event['provider_refund_id'] ?? null
                ),
                'failed' => $this->refunds->processFailedRefund(
                    $refund,
                    $event['provider_refund_id'] ?? null
                ),
                'processing' => $this->refunds->processProcessingRefund(
                    $refund,
                    $event['provider_refund_id'] ?? null
                ),
                'cancelled' => $this->refunds->processCancelledRefund($refund),
                'reversed' => $this->refunds->processReversedRefund(
                    $refund,
                    $event['provider_refund_id'] ?? null
                ),
                default => null,
            };

            if ($refund === null) {
                $paymentEvent->update([
                    'processing_status' => 'rejected',
                    'error_code' => 'unsupported_refund_status',
                    'processed_at' => now(),
                ]);

                return $paymentEvent;
            }

            $paymentEvent->update([
                'new_status' => $refund->status->value,
                'processing_status' => 'processed',
                'processed_at' => now(),
            ]);

            return $paymentEvent->fresh();
        });
    }

    public function recordReconciliation(Payment $payment, array $providerResult): PaymentReconciliation
    {
        $internalMinor = $this->toMinorUnits($payment->amount);
        $providerAmountValid = isset($providerResult['amount'])
            && preg_match('/^\d+(?:\.\d{1,2})?$/', trim((string) $providerResult['amount'])) === 1;
        $providerMinor = $providerAmountValid
            ? $this->toMinorUnits($providerResult['amount'])
            : null;
        $currencyMatches = isset($providerResult['currency'])
            && strtoupper($providerResult['currency']) === strtoupper($payment->currency);
        $transaction = $payment->transactions()
            ->whereIn('type', ['payment', 'cod_collection'])
            ->latest('id')
            ->first();
        $referenceMatches = $transaction !== null
            && ! empty($providerResult['provider_transaction_id'])
            && ! empty($transaction->provider_transaction_id)
            && hash_equals(
                (string) $transaction->provider_transaction_id,
                (string) $providerResult['provider_transaction_id']
            );
        $statusMatches = $this->providerStatusMatches(
            $payment->status,
            (string) ($providerResult['status'] ?? '')
        );
        $outcome = match (true) {
            ! $providerAmountValid => 'missing_or_invalid_amount',
            $providerMinor !== $internalMinor => 'amount_mismatch',
            ! $currencyMatches => 'currency_mismatch',
            ! $referenceMatches => 'reference_mismatch',
            ! $statusMatches => 'status_mismatch',
            default => 'matched',
        };

        return PaymentReconciliation::query()->create([
            'provider' => $payment->paymentMethod->provider ?? 'unknown',
            'provider_transaction_id' => $providerResult['provider_transaction_id'] ?? null,
            'payment_id' => $payment->id,
            'internal_amount' => $payment->amount,
            'provider_amount' => $providerResult['amount'] ?? null,
            'currency' => $providerResult['currency'] ?? null,
            'outcome' => $outcome,
            'source' => 'provider_status',
            'details' => ['provider_status' => $providerResult['status'] ?? null],
            'checked_at' => now(),
        ]);
    }

    private function providerStatusMatches(PaymentStatus $status, string $providerStatus): bool
    {
        $expected = match ($status) {
            PaymentStatus::PAID => ['paid', 'success', 'succeeded'],
            PaymentStatus::PENDING => ['pending'],
            PaymentStatus::PROCESSING => ['pending', 'processing'],
            PaymentStatus::FAILED => ['failed'],
            PaymentStatus::EXPIRED => ['expired'],
            PaymentStatus::CANCELLED => ['cancelled'],
            PaymentStatus::PARTIALLY_REFUNDED => ['partially_refunded'],
            PaymentStatus::REFUNDED => ['refunded'],
        };

        return in_array(strtolower($providerStatus), $expected, true);
    }

    private function recordEventIdCollision(
        string $provider,
        array $event,
        string $payloadHash
    ): PaymentEvent {
        return PaymentEvent::query()->create([
            'provider' => $provider,
            'event_type' => 'event_id_collision',
            'payload_hash' => $payloadHash,
            'signature_valid' => true,
            'processing_status' => 'rejected',
            'error_code' => 'event_id_payload_mismatch',
            'details' => ['event_id' => $event['event_id'] ?? null],
            'processed_at' => now(),
        ]);
    }

    private function syncGroupStatus(Payment $payment, OrderPaymentStatus $status): void
    {
        if ($payment->order_group_id !== null) {
            OrderGroup::query()->whereKey($payment->order_group_id)->update([
                'payment_status' => $status->value,
            ]);
            Order::query()->where('order_group_id', $payment->order_group_id)->update([
                'payment_status' => $status->value,
            ]);
        }
    }

    private function toMinorUnits(string|int|float $amount): int
    {
        $amount = trim((string) $amount);
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $amount)) {
            throw new HttpException(422, 'Invalid payment amount format.');
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '0');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }
}
