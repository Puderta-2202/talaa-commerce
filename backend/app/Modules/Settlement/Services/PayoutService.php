<?php

namespace App\Modules\Settlement\Services;

use App\Models\SellerLedgerEntry;
use App\Models\SellerPayout;
use App\Models\SellerPayoutEvent;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayoutService
{
    public function __construct(
        private readonly SettlementService $settlements
    ) {}

    public function request(User $user, array $data, string $idempotencyKey): array
    {
        return DB::transaction(function () use ($user, $data, $idempotencyKey): array {
            $store = Store::query()->lockForUpdate()->findOrFail((int) $data['store_id']);
            $requestHash = hash('sha256', json_encode([
                'store_id' => (int) $store->id,
                'bank_code' => trim($data['bank_code']),
                'bank_name' => trim((string) ($data['bank_name'] ?? '')),
                'account_holder_name' => trim($data['account_holder_name']),
                'account_number' => trim($data['account_number']),
            ], JSON_THROW_ON_ERROR));

            $existing = SellerPayout::query()
                ->where('store_id', $store->id)
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();
            if ($existing !== null) {
                if (! hash_equals($existing->request_hash, $requestHash)) {
                    abort(409, 'This idempotency key was already used with different payout details.');
                }

                return ['payout' => $existing, 'replayed' => true];
            }

            $balance = $this->settlements->balance((int) $store->id);
            if ($balance['negative_balance_minor'] > 0) {
                throw ValidationException::withMessages([
                    'balance' => 'A negative seller balance must be recovered before a payout can be requested.',
                ]);
            }
            $amount = $balance['available_balance_minor'];
            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'balance' => 'There is no available balance to request for payout.',
                ]);
            }

            $payout = SellerPayout::query()->create([
                'store_id' => $store->id,
                'requested_by' => $user->id,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
                'amount_minor' => $amount,
                'status' => 'requested',
                'bank_code' => trim($data['bank_code']),
                'bank_name' => isset($data['bank_name']) ? trim($data['bank_name']) : null,
                'account_holder_name' => trim($data['account_holder_name']),
                'account_number' => trim($data['account_number']),
                'requested_at' => now(),
            ]);

            $this->moveBalance($store, $payout, 'available', 'payout_processing', 'payout_hold');
            $this->recordEvent($payout, $user->id, null, 'requested');

            return ['payout' => $payout->fresh(), 'replayed' => false];
        });
    }

    public function approve(SellerPayout $payout, User $actor): SellerPayout
    {
        return DB::transaction(function () use ($payout, $actor): SellerPayout {
            [$store, $payout] = $this->lockPayout($payout);
            $this->assertTransitionActor($payout, $actor);
            $this->assertStatus($payout, 'requested');
            $this->assertNoActiveSettlementHold((int) $store->id);
            $payout->update([
                'status' => 'approved',
                'reviewed_by' => $actor->id,
                'approved_at' => now(),
            ]);
            $this->recordEvent($payout, $actor->id, 'requested', 'approved');

            return $payout->fresh();
        });
    }

    public function reject(SellerPayout $payout, User $actor, string $reason): SellerPayout
    {
        return DB::transaction(function () use ($payout, $actor, $reason): SellerPayout {
            [$store, $payout] = $this->lockPayout($payout);
            $this->assertTransitionActor($payout, $actor);
            $this->assertStatus($payout, 'requested');
            $payout->update([
                'status' => 'rejected',
                'reviewed_by' => $actor->id,
                'rejection_reason' => $reason,
            ]);
            $this->moveBalance($store, $payout, 'payout_processing', 'available', 'payout_release');
            $this->recordEvent($payout, $actor->id, 'requested', 'rejected', $reason);

            return $payout->fresh();
        });
    }

    public function process(SellerPayout $payout, User $actor, string $transferReference): SellerPayout
    {
        return DB::transaction(function () use ($payout, $actor, $transferReference): SellerPayout {
            [$store, $payout] = $this->lockPayout($payout);
            $this->assertTransitionActor($payout, $actor);
            $this->assertStatus($payout, 'approved');
            $this->assertNoActiveSettlementHold((int) $store->id);
            $payout->update([
                'status' => 'processing',
                'processed_by' => $actor->id,
                'transfer_reference' => $transferReference,
                'processed_at' => now(),
            ]);
            $this->recordEvent(
                $payout,
                $actor->id,
                'approved',
                'processing',
                transferReference: $transferReference
            );

            return $payout->fresh();
        });
    }

    public function complete(
        SellerPayout $payout,
        User $actor,
        string $evidenceReference
    ): SellerPayout {
        return DB::transaction(function () use ($payout, $actor, $evidenceReference): SellerPayout {
            [$store, $payout] = $this->lockPayout($payout);
            $this->assertTransitionActor($payout, $actor);
            $this->assertStatus($payout, 'processing');
            $this->assertNoActiveSettlementHold((int) $store->id);
            if ($payout->transfer_reference === null) {
                throw ValidationException::withMessages([
                    'transfer_reference' => 'A transfer reference is required before payout completion.',
                ]);
            }

            $payout->update([
                'status' => 'completed',
                'completion_evidence' => $evidenceReference,
                'completed_at' => now(),
            ]);
            $this->moveBalance($store, $payout, 'payout_processing', 'paid_out', 'payout_completed');
            $this->recordEvent(
                $payout,
                $actor->id,
                'processing',
                'completed',
                transferReference: $payout->transfer_reference,
                evidenceReference: $evidenceReference
            );

            return $payout->fresh();
        });
    }

    public function fail(SellerPayout $payout, User $actor, string $reason): SellerPayout
    {
        return DB::transaction(function () use ($payout, $actor, $reason): SellerPayout {
            [$store, $payout] = $this->lockPayout($payout);
            $this->assertTransitionActor($payout, $actor);
            $this->assertStatus($payout, 'processing');
            $payout->update([
                'status' => 'failed',
                'failure_reason' => $reason,
            ]);
            $this->moveBalance($store, $payout, 'payout_processing', 'available', 'payout_release');
            $this->recordEvent(
                $payout,
                $actor->id,
                'processing',
                'failed',
                $reason,
                $payout->transfer_reference
            );

            return $payout->fresh();
        });
    }

    public function cancel(SellerPayout $payout, User $actor): SellerPayout
    {
        return DB::transaction(function () use ($payout, $actor): SellerPayout {
            [$store, $payout] = $this->lockPayout($payout);
            abort_unless((int) $payout->requested_by === (int) $actor->id, 404);
            $this->assertStatus($payout, 'requested');
            $payout->update(['status' => 'cancelled']);
            $this->moveBalance($store, $payout, 'payout_processing', 'available', 'payout_release');
            $this->recordEvent($payout, $actor->id, 'requested', 'cancelled');

            return $payout->fresh();
        });
    }

    public function present(SellerPayout $payout): array
    {
        return [
            'id' => $payout->id,
            'store_id' => $payout->store_id,
            'amount_minor' => $payout->amount_minor,
            'currency' => 'IDR',
            'status' => $payout->status,
            'bank_code' => $payout->bank_code,
            'bank_name' => $payout->bank_name,
            'account_holder_name_masked' => $payout->maskedAccountHolderName(),
            'account_number_masked' => $payout->maskedAccountNumber(),
            'transfer_reference' => $payout->transfer_reference,
            'rejection_reason' => $payout->rejection_reason,
            'failure_reason' => $payout->failure_reason,
            'completion_evidence' => $payout->completion_evidence,
            'requested_at' => $payout->requested_at,
            'approved_at' => $payout->approved_at,
            'processed_at' => $payout->processed_at,
            'completed_at' => $payout->completed_at,
            'events' => $payout->relationLoaded('events')
                ? $payout->events->map(fn ($event): array => [
                    'from_status' => $event->from_status,
                    'to_status' => $event->to_status,
                    'reason' => $event->reason,
                    'transfer_reference' => $event->transfer_reference,
                    'evidence_reference' => $event->evidence_reference,
                    'created_at' => $event->created_at,
                    'actor_id' => $event->actor_id,
                ])
                : null,
        ];
    }

    private function lockPayout(SellerPayout $payout): array
    {
        $storeId = SellerPayout::query()->whereKey($payout->id)->value('store_id');
        $store = Store::query()->lockForUpdate()->findOrFail($storeId);
        $payout = SellerPayout::query()->lockForUpdate()->findOrFail($payout->id);

        return [$store, $payout];
    }

    private function assertTransitionActor(SellerPayout $payout, User $actor): void
    {
        abort_if(
            (int) $payout->requested_by === (int) $actor->id,
            403,
            'The payout requester cannot approve or process their own payout.'
        );
    }

    private function assertStatus(SellerPayout $payout, string $expected): void
    {
        if ($payout->status !== $expected) {
            throw ValidationException::withMessages([
                'status' => "Payout must be {$expected} before this transition.",
            ]);
        }
    }

    private function assertNoActiveSettlementHold(int $storeId): void
    {
        if ($this->settlements->hasActiveHoldForStore($storeId)) {
            throw ValidationException::withMessages([
                'payout' => 'An active return or dispute settlement hold must be resolved before payout processing.',
            ]);
        }
    }

    private function moveBalance(
        Store $store,
        SellerPayout $payout,
        string $fromBucket,
        string $toBucket,
        string $entryType
    ): void {
        $amount = (int) $payout->amount_minor;
        $reference = "payout:{$payout->id}:{$entryType}";
        $this->insertLedgerEntry($store, $payout, $entryType, $fromBucket, 'debit', $amount, $reference.":{$fromBucket}");
        $this->insertLedgerEntry($store, $payout, $entryType, $toBucket, 'credit', $amount, $reference.":{$toBucket}");
    }

    private function insertLedgerEntry(
        Store $store,
        SellerPayout $payout,
        string $entryType,
        string $bucket,
        string $direction,
        int $amount,
        string $idempotencyReference
    ): void {
        SellerLedgerEntry::query()->firstOrCreate(
            ['idempotency_reference' => $idempotencyReference],
            [
                'store_id' => $store->id,
                'payout_id' => $payout->id,
                'entry_type' => $entryType,
                'balance_bucket' => $bucket,
                'direction' => $direction,
                'amount_minor' => $amount,
                'reference' => "PAYOUT-{$payout->id}",
                'description' => "Payout {$payout->id}: {$entryType}",
                'created_at' => now(),
            ]
        );
    }

    private function recordEvent(
        SellerPayout $payout,
        int $actorId,
        ?string $from,
        string $to,
        ?string $reason = null,
        ?string $transferReference = null,
        ?string $evidenceReference = null
    ): void {
        SellerPayoutEvent::query()->create([
            'payout_id' => $payout->id,
            'actor_id' => $actorId,
            'from_status' => $from,
            'to_status' => $to,
            'reason' => $reason,
            'transfer_reference' => $transferReference,
            'evidence_reference' => $evidenceReference,
        ]);
    }
}
