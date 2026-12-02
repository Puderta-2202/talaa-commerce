<?php

namespace App\Modules\StoreManagement\Services;

use App\Models\SellerApplication;
use App\Models\Store;
use App\Models\StoreMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StoreService
{
    /**
     * Create a store for an approved seller.
     */
    public function create(User $user, array $data): Store
    {
        return DB::transaction(function () use ($user, $data) {

            // Find the seller's approved application.
            $application = SellerApplication::query()
                ->where('user_id', $user->id)
                ->where('status', 'approved')
                ->lockForUpdate()
                ->first();

            if (!$application) {
                throw ValidationException::withMessages([
                    'seller_application' => [
                        'You must have an approved seller application to create a store.'
                    ],
                ]);
            }

            // Prevent duplicate store creation.
            $existingStore = Store::where(
                'seller_application_id',
                $application->id
            )->exists();

            if ($existingStore) {
                throw ValidationException::withMessages([
                    'store' => [
                        'A store has already been created for this seller application.'
                    ],
                ]);
            }

            // Generate unique store slug.
            $baseSlug = Str::slug($data['name']);
            $slug = $baseSlug;
            $counter = 1;

            while (Store::where('slug', $slug)->exists()) {
                $slug = $baseSlug . '-' . $counter;
                $counter++;
            }

            // Create store.
            $store = Store::create([
                'seller_application_id' => $application->id,
                'owner_id' => $user->id,
                'name' => $data['name'],
                'slug' => $slug,
                'description' => $data['description'] ?? null,
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'website' => $data['website'] ?? null,
                'status' => 'pending',
            ]);

            // Add store owner as a member.
            StoreMember::create([
                'store_id' => $store->id,
                'user_id' => $user->id,
                'role' => 'manager',
                'status' => 'active',
            ]);

            return $store->load([
                'owner',
                'sellerApplication',
                'members.user',
            ]);
        });
    }
}
