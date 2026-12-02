<?php

namespace App\Modules\StoreManagement\Services;

use App\Models\Store;
use App\Models\StoreReview;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StoreActivationService
{
    /**
     * Activate a pending store.
     */
    public function activate(
        Store $store,
        User $reviewer,
        ?string $notes = null
    ): Store {
        return DB::transaction(function () use (
            $store,
            $reviewer,
            $notes
        ) {
            $store = Store::query()
                ->lockForUpdate()
                ->findOrFail($store->id);

            if ($store->status !== 'pending') {
                throw ValidationException::withMessages([
                    'status' => [
                        'Only pending stores can be activated.'
                    ],
                ]);
            }

            $store->update([
                'status' => 'active',
                'activated_at' => now(),
            ]);

            StoreReview::create([
                'store_id' => $store->id,
                'reviewer_id' => $reviewer->id,
                'action' => 'activated',
                'notes' => $notes,
            ]);

            return $store->fresh([
                'owner',
                'sellerApplication',
                'members.user',
                'reviews.reviewer',
            ]);
        });
    }

    /**
     * Reject a pending store.
     */
    public function reject(
        Store $store,
        User $reviewer,
        string $reason
    ): Store {
        return DB::transaction(function () use (
            $store,
            $reviewer,
            $reason
        ) {
            $store = Store::query()
                ->lockForUpdate()
                ->findOrFail($store->id);

            if ($store->status !== 'pending') {
                throw ValidationException::withMessages([
                    'status' => [
                        'Only pending stores can be rejected.'
                    ],
                ]);
            }

            $store->update([
                'status' => 'rejected',
            ]);

            StoreReview::create([
                'store_id' => $store->id,
                'reviewer_id' => $reviewer->id,
                'action' => 'rejected',
                'notes' => $reason,
            ]);

            return $store->fresh([
                'owner',
                'sellerApplication',
                'members.user',
                'reviews.reviewer',
            ]);
        });
    }
}
