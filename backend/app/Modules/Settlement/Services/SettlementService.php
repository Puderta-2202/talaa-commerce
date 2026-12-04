<?php

namespace App\Modules\Settlement\Services;

use App\Enums\OrderPaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentRefundOrderAllocation;
use App\Models\SellerLedgerEntry;
use App\Models\SellerPayout;
use App\Models\SettlementHold;
use App\Models\SettlementHoldEvent;
use App\Models\SettlementPolicy;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use LogicException;

class SettlementService
{
    private const BUCKETS = ['pending', 'available', 'payout_processing', 'paid_out'];

    public function policy(): SettlementPolicy
    {
        return SettlementPolicy::query()->firstOrCreate(
            ['id' => 1],
            [
                'eligible_order_statuses' => ['delivered', 'completed'],
                'require_shipment_delivered' => true,
                'release_delay_days' => 0,
                'block_pending_refunds' => true,
            ]
        );
    }

    public function updatePolicy(array $data): SettlementPolicy
    {
        return DB::transaction(function () use ($data): SettlementPolicy {
            $policy = SettlementPolicy::query()->lockForUpdate()->find(1);
            if ($policy === null) {
                $policy = $this->policy();
                $policy = SettlementPolicy::query()->lockForUpdate()->findOrFail(1);
            }

            $policy->update($data);

            return $policy->fresh();
        });
    }

    public function synchronizeAndRelease(): int
    {
        $processed = 0;
        Order::query()
            ->whereIn('payment_status', [
                OrderPaymentStatus::PAID->value,
                OrderPaymentStatus::PARTIALLY_REFUNDED->value,
                OrderPaymentStatus::REFUNDED->value,
            ])
            ->whereNotNull('pricing_snapshot')
            ->orderBy('id')
            ->chunkById(100, function ($orders) use (&$processed): void {
                foreach ($orders as $order) {
                    if ($this->recordPaidOrderEarnings($order)) {
                        $processed++;
                    }

                    if ($this->releaseIfEligible($order)) {
                        $processed++;
                    }
                }
            });

        return $processed;
    }

    public function recordPaidOrderEarnings(Order $order): bool
    {
        $metadata = Order::query()->whereKey($order->id)->firstOrFail(['id', 'store_id']);

        return DB::transaction(function () use ($metadata): bool {
            Store::query()->lockForUpdate()->findOrFail($metadata->store_id);
            $order = Order::query()->lockForUpdate()->findOrFail($metadata->id);

            if (SellerLedgerEntry::query()
                ->where('idempotency_reference', "order:{$order->id}:earning")
                ->exists()) {
                return false;
            }

            if (! in_array($order->payment_status, [
                OrderPaymentStatus::PAID,
                OrderPaymentStatus::PARTIALLY_REFUNDED,
                OrderPaymentStatus::REFUNDED,
            ], true)) {
                return false;
            }

            $snapshot = $order->pricing_snapshot;
            $buyer = $snapshot['buyer'] ?? null;
            $seller = $snapshot['seller'] ?? null;
            if (! is_array($buyer) || ! is_array($seller)
                || ! isset($buyer['gross_subtotal_minor'], $seller['settlement_minor'])) {
                return false;
            }

            $gross = $this->nonNegativeMinor($buyer['gross_subtotal_minor'], 'gross_subtotal_minor');
            $sellerDiscount = $this->nonNegativeMinor($seller['seller_funded_discount_minor'] ?? 0, 'seller_funded_discount_minor');
            $commission = $this->nonNegativeMinor($seller['commission_minor'] ?? 0, 'commission_minor');
            $serviceFee = $this->nonNegativeMinor($seller['service_fee_minor'] ?? 0, 'service_fee_minor');
            $fixedFee = $this->nonNegativeMinor($seller['fixed_fee_minor'] ?? 0, 'fixed_fee_minor');
            $settlement = $this->nonNegativeMinor($seller['settlement_minor'], 'settlement_minor');

            if ($gross - $sellerDiscount - $commission - $serviceFee - $fixedFee !== $settlement) {
                throw new LogicException("Order {$order->id} seller snapshot does not reconcile to its settlement.");
            }

            $groupId = (int) $order->order_group_id;
            $this->insertEntry($order, $groupId, null, null, 'order_earning', 'pending', 'credit', $gross,
                "order:{$order->id}:earning", "Gross product earnings for order {$order->order_number}");
            $this->insertEntry($order, $groupId, null, null, 'seller_discount', 'pending', 'debit', $sellerDiscount,
                "order:{$order->id}:seller_discount", "Seller-funded discounts for order {$order->order_number}");
            $this->insertEntry($order, $groupId, null, null, 'platform_commission', 'pending', 'debit', $commission,
                "order:{$order->id}:platform_commission", "Platform commission for order {$order->order_number}");
            $this->insertEntry($order, $groupId, null, null, 'service_fee', 'pending', 'debit', $serviceFee,
                "order:{$order->id}:service_fee", "Service fee for order {$order->order_number}");
            $this->insertEntry($order, $groupId, null, null, 'fixed_fee', 'pending', 'debit', $fixedFee,
                "order:{$order->id}:fixed_fee", "Seller fixed fee for order {$order->order_number}", [
                    'basis' => $seller['fixed_fee_basis'] ?? null,
                    'policy_sources' => $seller['fixed_fee_policy_sources'] ?? [],
                ]);

            return true;
        });
    }

    public function releaseIfEligible(Order $order): bool
    {
        $metadata = Order::query()->whereKey($order->id)->firstOrFail(['id', 'store_id']);

        return DB::transaction(function () use ($metadata): bool {
            Store::query()->lockForUpdate()->findOrFail($metadata->store_id);
            $order = Order::query()->lockForUpdate()->findOrFail($metadata->id);
            if (! $this->isEligible($order)) {
                return false;
            }

            $pending = $this->bucketBalance((int) $order->store_id, 'pending', $order->id);
            if ($pending <= 0) {
                return false;
            }

            $reference = "order:{$order->id}:settlement_release";
            if (SellerLedgerEntry::query()->where('idempotency_reference', $reference.':pending')->exists()) {
                return false;
            }

            $groupId = (int) $order->order_group_id;
            $this->insertEntry($order, $groupId, null, null, 'settlement_release', 'pending', 'debit',
                $pending, $reference.':pending', "Release pending earnings for order {$order->order_number}");
            $this->insertEntry($order, $groupId, null, null, 'settlement_release', 'available', 'credit',
                $pending, $reference.':available', "Make eligible earnings available for order {$order->order_number}");

            return true;
        });
    }

    public function recordRefundAllocations(
        PaymentRefund $refund,
        array $allocations,
        int $actorId
    ): array {
        return DB::transaction(function () use ($refund, $allocations, $actorId): array {
            $paymentId = PaymentRefund::query()->whereKey($refund->id)->value('payment_id');
            $payment = Payment::query()->lockForUpdate()->findOrFail($paymentId);
            $refund = PaymentRefund::query()->lockForUpdate()->findOrFail($refund->id);

            $normalized = collect($allocations)
                ->map(fn (array $allocation): array => [
                    'order_id' => (int) $allocation['order_id'],
                    'refund_amount_minor' => (int) $allocation['refund_amount_minor'],
                    'seller_debit_minor' => (int) $allocation['seller_debit_minor'],
                    'platform_funded_minor' => (int) $allocation['platform_funded_minor'],
                ])
                ->sortBy('order_id')
                ->values()
                ->all();
            if (count(array_unique(array_column($normalized, 'order_id'))) !== count($normalized)) {
                throw ValidationException::withMessages([
                    'allocations' => 'Only one allocation per order is allowed.',
                ]);
            }

            $allocationHash = hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
            $existing = PaymentRefundOrderAllocation::query()
                ->where('payment_refund_id', $refund->id)
                ->orderBy('order_id')
                ->get();
            if ($existing->isNotEmpty()) {
                $stored = $existing->map(fn (PaymentRefundOrderAllocation $allocation): array => [
                    'order_id' => (int) $allocation->order_id,
                    'refund_amount_minor' => (int) $allocation->refund_amount_minor,
                    'seller_debit_minor' => (int) $allocation->seller_debit_minor,
                    'platform_funded_minor' => (int) $allocation->platform_funded_minor,
                ])->all();
                if (! hash_equals(
                    hash('sha256', json_encode($stored, JSON_THROW_ON_ERROR)),
                    $allocationHash
                )) {
                    abort(409, 'This refund already has different immutable order allocations.');
                }

                return $existing->all();
            }

            if ($refund->status->value !== 'pending'
                || $refund->provider_idempotency_key !== null) {
                throw ValidationException::withMessages([
                    'allocations' => 'Refund allocations must be recorded before provider initiation.',
                ]);
            }

            $refundAmountMinor = $this->amountToMinor((string) $refund->amount);
            if (array_sum(array_column($normalized, 'refund_amount_minor')) !== $refundAmountMinor) {
                throw ValidationException::withMessages([
                    'allocations' => 'Order refund allocations must equal the refund amount.',
                ]);
            }

            $orders = $payment->order_group_id !== null
                ? Order::query()->where('order_group_id', $payment->order_group_id)->get()->keyBy('id')
                : Order::query()->whereKey($payment->order_id)->get()->keyBy('id');
            foreach ($normalized as $allocation) {
                $order = $orders->get($allocation['order_id']);
                if ($order === null || $allocation['refund_amount_minor'] <= 0
                    || $allocation['seller_debit_minor'] < 0
                    || $allocation['platform_funded_minor'] < 0
                    || $allocation['refund_amount_minor'] < $allocation['seller_debit_minor'] + $allocation['platform_funded_minor']) {
                    throw ValidationException::withMessages([
                        'allocations' => 'Each refund allocation must reference an order in this payment and have valid amounts.',
                    ]);
                }

                $sellerEntitlement = (int) ($order->pricing_snapshot['seller']['settlement_minor'] ?? -1);
                if ($sellerEntitlement < 0) {
                    throw ValidationException::withMessages([
                        'allocations' => "Order {$order->id} has no seller settlement snapshot.",
                    ]);
                }

                $reservedSellerDebit = PaymentRefundOrderAllocation::query()
                    ->where('order_id', $order->id)
                    ->whereHas('refund', fn (Builder $query) => $query->whereIn('status', [
                        'pending',
                        'processing',
                        'success',
                    ]))
                    ->sum('seller_debit_minor');
                if ($reservedSellerDebit + $allocation['seller_debit_minor'] > $sellerEntitlement) {
                    throw ValidationException::withMessages([
                        'allocations' => "Seller debit allocations exceed the snapshot entitlement for order {$order->id}.",
                    ]);
                }
            }

            $created = [];
            foreach ($normalized as $allocation) {
                $created[] = PaymentRefundOrderAllocation::query()->create([
                    ...$allocation,
                    'other_refund_minor' => $allocation['refund_amount_minor']
                        - $allocation['seller_debit_minor']
                        - $allocation['platform_funded_minor'],
                    'payment_refund_id' => $refund->id,
                    'allocated_by' => $actorId,
                ]);
            }

            return $created;
        });
    }

    public function applySuccessfulRefund(PaymentRefund $refund): void
    {
        $allocations = PaymentRefundOrderAllocation::query()
            ->where('payment_refund_id', $refund->id)
            ->orderBy('order_id')
            ->get();
        if ($allocations->isEmpty()) {
            return;
        }

        foreach ($allocations as $allocation) {
            $order = Order::query()->findOrFail($allocation->order_id);
            $this->recordPaidOrderEarnings($order);
            $this->recordRefundDebit($refund, $allocation, $order);
        }
    }

    public function reverseSuccessfulRefund(PaymentRefund $refund): void
    {
        $debits = SellerLedgerEntry::query()
            ->where('payment_refund_id', $refund->id)
            ->where('entry_type', 'refund_debit')
            ->where('direction', 'debit')
            ->orderBy('order_id')
            ->orderBy('balance_bucket')
            ->get();

        foreach ($debits as $debit) {
            $order = Order::query()->findOrFail($debit->order_id);
            Store::query()->lockForUpdate()->findOrFail($order->store_id);
            $this->insertEntry(
                $order,
                (int) $order->order_group_id,
                (int) $refund->id,
                null,
                'refund_reversal',
                $debit->balance_bucket,
                'credit',
                (int) $debit->amount_minor,
                "refund:{$refund->id}:order:{$order->id}:reversal:{$debit->balance_bucket}",
                "Reverse seller refund debit for order {$order->order_number}"
            );
        }
    }

    public function balance(int $storeId): array
    {
        $balances = array_fill_keys(self::BUCKETS, 0);
        $rows = SellerLedgerEntry::query()
            ->where('store_id', $storeId)
            ->select('balance_bucket')
            ->selectRaw("SUM(CASE WHEN direction = 'credit' THEN amount_minor ELSE -amount_minor END) AS balance_minor")
            ->groupBy('balance_bucket')
            ->get();

        foreach ($rows as $row) {
            $balances[$row->balance_bucket] = (int) $row->balance_minor;
        }

        $held = $this->heldAvailableBalance($storeId);
        $available = $balances['available'];

        return [
            'currency' => 'IDR',
            'arithmetic_unit' => 'one_hundredth_idr',
            'pending_balance_minor' => $balances['pending'],
            'available_balance_minor' => max($available - $held, 0),
            'held_balance_minor' => $held,
            'payout_processing_balance_minor' => $balances['payout_processing'],
            'paid_out_total_minor' => $balances['paid_out'],
            'negative_balance_minor' => max(-$available, 0) + max(-$balances['pending'], 0),
        ];
    }

    public function placeHold(
        Order $order,
        string $reference,
        string $reason,
        ?int $actorId = null,
        ?int $returnId = null,
        ?int $disputeId = null
    ): SettlementHold {
        return DB::transaction(function () use (
            $order,
            $reference,
            $reason,
            $actorId,
            $returnId,
            $disputeId
        ): SettlementHold {
            Store::query()->lockForUpdate()->findOrFail($order->store_id);
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $hold = SettlementHold::query()->where('idempotency_reference', $reference)
                ->lockForUpdate()->first();
            if ($hold !== null) {
                return $hold;
            }

            $payoutAtRisk = SellerPayout::query()
                ->where('store_id', $lockedOrder->store_id)
                ->whereIn('status', ['processing', 'completed'])
                ->exists();
            $hold = SettlementHold::query()->create([
                'store_id' => $lockedOrder->store_id,
                'order_id' => $lockedOrder->id,
                'return_id' => $returnId,
                'dispute_id' => $disputeId,
                'idempotency_reference' => $reference,
                'reason' => $reason,
                'status' => 'active',
                'payout_at_risk' => $payoutAtRisk,
                'created_by' => $actorId,
            ]);
            SettlementHoldEvent::query()->create([
                'settlement_hold_id' => $hold->id,
                'actor_id' => $actorId,
                'event_type' => $payoutAtRisk ? 'placed_during_or_after_payout' : 'placed',
                'to_status' => 'active',
                'reason' => $payoutAtRisk
                    ? $reason.' A payout is processing or has completed; manual transfer reconciliation is required.'
                    : $reason,
                'created_at' => now(),
            ]);

            return $hold;
        });
    }

    public function releaseHoldsForReturn(int $returnId, ?int $actorId, string $reason): int
    {
        return $this->releaseHolds(
            SettlementHold::query()->where('return_id', $returnId),
            $actorId,
            $reason
        );
    }

    public function releaseHoldsForDispute(int $disputeId, ?int $actorId, string $reason): int
    {
        return $this->releaseHolds(
            SettlementHold::query()->where('dispute_id', $disputeId),
            $actorId,
            $reason
        );
    }

    public function hasActiveHoldForStore(int $storeId): bool
    {
        if (! Schema::hasTable('settlement_holds')) {
            return false;
        }

        return SettlementHold::query()
            ->where('store_id', $storeId)
            ->where('status', 'active')
            ->exists();
    }

    public function manualAdjustment(User $actor, array $data): SellerLedgerEntry
    {
        return DB::transaction(function () use ($actor, $data): SellerLedgerEntry {
            $store = Store::query()->lockForUpdate()->findOrFail((int) $data['store_id']);
            $existing = SellerLedgerEntry::query()
                ->where('idempotency_reference', $data['idempotency_reference'])
                ->lockForUpdate()
                ->first();
            if ($existing !== null) {
                $sameRequest = (int) $existing->store_id === (int) $store->id
                    && $existing->entry_type === 'manual_adjustment'
                    && $existing->balance_bucket === $data['balance_bucket']
                    && $existing->direction === $data['direction']
                    && (int) $existing->amount_minor === (int) $data['amount_minor']
                    && $existing->reference === $data['reference']
                    && $existing->description === $data['description'];
                abort_unless($sameRequest, 409, 'This ledger idempotency reference was already used with different data.');

                return $existing;
            }

            return SellerLedgerEntry::query()->create([
                'store_id' => $store->id,
                'entry_type' => 'manual_adjustment',
                'balance_bucket' => $data['balance_bucket'],
                'direction' => $data['direction'],
                'amount_minor' => (int) $data['amount_minor'],
                'reference' => $data['reference'],
                'idempotency_reference' => $data['idempotency_reference'],
                'description' => $data['description'],
                'metadata' => ['actor_id' => $actor->id],
                'created_at' => now(),
            ]);
        });
    }

    public function ledgerQuery(?int $storeId = null): Builder
    {
        return SellerLedgerEntry::query()
            ->when($storeId !== null, fn (Builder $query) => $query->where('store_id', $storeId))
            ->with(['store:id,name', 'order:id,order_number', 'orderGroup:id,order_group_number', 'payout:id,status'])
            ->orderByDesc('id');
    }

    private function isEligible(Order $order): bool
    {
        if (Schema::hasTable('settlement_holds')
            && SettlementHold::query()->where('order_id', $order->id)->where('status', 'active')->exists()) {
            return false;
        }

        $policy = SettlementPolicy::query()->lockForUpdate()->find(1) ?? $this->policy();
        $statuses = $policy->eligible_order_statuses ?? [];
        if (! in_array($order->status->value, $statuses, true)
            || $order->payment_status !== OrderPaymentStatus::PAID) {
            return false;
        }

        if ($policy->require_shipment_delivered) {
            $shipment = $order->shipment()->first();
            if ($shipment === null || $shipment->status !== 'delivered') {
                return false;
            }
        }

        if ($policy->release_delay_days > 0) {
            $deliveredAt = $order->delivered_at;
            if ($deliveredAt === null || $deliveredAt->copy()->addDays($policy->release_delay_days)->isFuture()) {
                return false;
            }
        }

        if ($policy->block_pending_refunds) {
            $hasOpenRefund = PaymentRefund::query()
                ->whereIn('status', ['pending', 'processing'])
                ->whereHas('payment', function (Builder $query) use ($order): void {
                    if ($order->order_group_id !== null) {
                        $query->where('order_group_id', $order->order_group_id);
                    } else {
                        $query->where('order_id', $order->id);
                    }
                })
                ->exists();
            if ($hasOpenRefund) {
                return false;
            }
        }

        return true;
    }

    private function recordRefundDebit(
        PaymentRefund $refund,
        PaymentRefundOrderAllocation $allocation,
        Order $order
    ): void {
        $sellerDebit = (int) $allocation->seller_debit_minor;
        if ($sellerDebit === 0) {
            return;
        }

        Store::query()->lockForUpdate()->findOrFail($order->store_id);
        $pending = max($this->bucketBalance((int) $order->store_id, 'pending', $order->id), 0);
        $pendingDebit = min($pending, $sellerDebit);
        $availableDebit = $sellerDebit - $pendingDebit;
        $groupId = (int) $order->order_group_id;
        $base = "refund:{$refund->id}:order:{$order->id}";

        $this->insertEntry($order, $groupId, $refund->id, null, 'refund_debit', 'pending', 'debit',
            $pendingDebit, $base.':pending', "Seller refund debit for order {$order->order_number}");
        $this->insertEntry($order, $groupId, $refund->id, null, 'refund_debit', 'available', 'debit',
            $availableDebit, $base.':available', "Seller refund debit for order {$order->order_number}");
    }

    private function insertEntry(
        Order $order,
        int $orderGroupId,
        ?int $refundId,
        ?int $payoutId,
        string $type,
        string $bucket,
        string $direction,
        int $amount,
        string $idempotencyReference,
        string $description,
        array $metadata = []
    ): void {
        if ($amount <= 0) {
            return;
        }

        SellerLedgerEntry::query()->firstOrCreate(
            ['idempotency_reference' => $idempotencyReference],
            [
                'store_id' => $order->store_id,
                'order_id' => $order->id,
                'order_group_id' => $orderGroupId,
                'payment_refund_id' => $refundId,
                'payout_id' => $payoutId,
                'entry_type' => $type,
                'balance_bucket' => $bucket,
                'direction' => $direction,
                'amount_minor' => $amount,
                'reference' => $refundId !== null ? "REF-{$refundId}" : "ORD-{$order->id}",
                'description' => $description,
                'metadata' => $metadata === [] ? null : $metadata,
                'created_at' => now(),
            ]
        );
    }

    private function bucketBalance(int $storeId, string $bucket, ?int $orderId = null): int
    {
        $query = SellerLedgerEntry::query()
            ->where('store_id', $storeId)
            ->where('balance_bucket', $bucket)
            ->when($orderId !== null, fn (Builder $builder) => $builder->where('order_id', $orderId));

        $credits = (int) (clone $query)->where('direction', 'credit')->sum('amount_minor');
        $debits = (int) (clone $query)->where('direction', 'debit')->sum('amount_minor');

        return $credits - $debits;
    }

    private function heldAvailableBalance(int $storeId): int
    {
        if (! Schema::hasTable('settlement_holds')) {
            return 0;
        }

        $holds = SettlementHold::query()
            ->where('store_id', $storeId)
            ->where('status', 'active')
            ->select('order_id')
            ->distinct()
            ->pluck('order_id');

        $held = 0;
        foreach ($holds as $orderId) {
            $held += max($this->bucketBalance($storeId, 'available', (int) $orderId), 0);
        }

        return min($held, max($this->bucketBalance($storeId, 'available'), 0));
    }

    private function releaseHolds(
        Builder $query,
        ?int $actorId,
        string $reason
    ): int {
        if (! Schema::hasTable('settlement_holds')) {
            return 0;
        }

        return DB::transaction(function () use ($query, $actorId, $reason): int {
            $storeIds = (clone $query)
                ->where('status', 'active')
                ->distinct()
                ->pluck('store_id');
            if ($storeIds->isEmpty()) {
                return 0;
            }
            Store::query()->whereIn('id', $storeIds)->orderBy('id')->lockForUpdate()->get();
            $holds = (clone $query)->where('status', 'active')->orderBy('id')->lockForUpdate()->get();
            foreach ($holds as $hold) {
                $hold->update([
                    'status' => 'released',
                    'released_by' => $actorId,
                    'release_reason' => $reason,
                    'released_at' => now(),
                ]);
                SettlementHoldEvent::query()->create([
                    'settlement_hold_id' => $hold->id,
                    'actor_id' => $actorId,
                    'event_type' => 'released',
                    'from_status' => 'active',
                    'to_status' => 'released',
                    'reason' => $reason,
                    'created_at' => now(),
                ]);
            }

            return $holds->count();
        });
    }

    private function nonNegativeMinor(mixed $value, string $field): int
    {
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            throw new LogicException("Invalid {$field} in immutable pricing snapshot.");
        }
        $minor = (int) $value;
        if ($minor < 0) {
            throw new LogicException("Negative {$field} in immutable pricing snapshot.");
        }

        return $minor;
    }

    private function amountToMinor(string $amount): int
    {
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', trim($amount))) {
            throw new LogicException('Invalid payment refund amount format.');
        }

        [$whole, $fraction] = array_pad(explode('.', trim($amount), 2), 2, '0');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }
}
