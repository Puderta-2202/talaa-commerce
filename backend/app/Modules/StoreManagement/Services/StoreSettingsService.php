<?php

namespace App\Modules\StoreManagement\Services;

use App\Models\Store;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StoreSettingsService
{
    /**
     * Update store settings.
     */
    public function update(
        Store $store,
        User $user,
        array $data
    ): Store {
        return DB::transaction(function () use ($store, $user, $data) {

            // Lock store during update.
            $store = Store::query()
                ->lockForUpdate()
                ->findOrFail($store->id);

            // Check whether user is the store owner.
            $isOwner = (int) $store->owner_id === (int) $user->id;

            // Check whether user is an active store manager.
            $isManager = $store->members()
                ->where('user_id', $user->id)
                ->where('role', 'manager')
                ->where('status', 'active')
                ->exists();

            if (!$isOwner && !$isManager) {
                throw new AuthorizationException(
                    'You are not authorized to update this store.'
                );
            }

            // Update slug when store name changes.
            if (
                isset($data['name']) &&
                $data['name'] !== $store->name
            ) {
                $baseSlug = Str::slug($data['name']);
                $slug = $baseSlug;
                $counter = 1;

                while (
                    Store::where('slug', $slug)
                        ->where('id', '!=', $store->id)
                        ->exists()
                ) {
                    $slug = $baseSlug . '-' . $counter;
                    $counter++;
                }

                $data['slug'] = $slug;
            }

            // Update allowed fields only.
            $store->update($data);

            return $store->fresh([
                'owner',
                'sellerApplication',
                'members.user',
            ]);
        });
    }
}
