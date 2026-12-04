<?php

namespace App\Modules\Address\Services;

use App\Models\Address;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class AddressService
{
    public function listForUser(int $userId): Collection
    {
        return Address::query()
            ->where('user_id', $userId)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();
    }

    public function findForUser(int $userId, int $addressId): Address
    {
        return Address::query()
            ->where('user_id', $userId)
            ->findOrFail($addressId);
    }

    public function createForUser(int $userId, array $data): Address
    {
        return DB::transaction(function () use ($userId, $data): Address {
            $user = $this->lockUser($userId);
            $isFirstAddress = ! $user->addresses()->exists();
            $makeDefault = (bool) ($data['is_default'] ?? false) || $isFirstAddress;
            unset($data['is_default']);

            if ($makeDefault) {
                $user->addresses()->update(['is_default' => false]);
            }

            return $user->addresses()->create([
                ...$data,
                'is_default' => $makeDefault,
            ]);
        });
    }

    public function updateForUser(int $userId, int $addressId, array $data): Address
    {
        return DB::transaction(function () use ($userId, $addressId, $data): Address {
            $user = $this->lockUser($userId);
            $address = $user->addresses()
                ->whereKey($addressId)
                ->lockForUpdate()
                ->firstOrFail();
            $requestedDefault = array_key_exists('is_default', $data)
                ? (bool) $data['is_default']
                : null;
            unset($data['is_default']);

            $address->fill($data);

            if ($requestedDefault === true) {
                $user->addresses()
                    ->whereKeyNot($address->id)
                    ->update(['is_default' => false]);
                $address->is_default = true;
                $address->save();
            } elseif ($requestedDefault === false && $address->is_default) {
                $nextAddress = $this->oldestAddress(
                    $user,
                    exceptAddressId: $address->id
                );

                if ($nextAddress) {
                    $address->is_default = false;
                    $address->save();
                    $nextAddress->is_default = true;
                    $nextAddress->save();
                } else {
                    $address->save();
                }
            } else {
                $address->save();
            }

            return $address->refresh();
        });
    }

    public function deleteForUser(int $userId, int $addressId): void
    {
        DB::transaction(function () use ($userId, $addressId): void {
            $user = $this->lockUser($userId);
            $address = $user->addresses()
                ->whereKey($addressId)
                ->lockForUpdate()
                ->firstOrFail();
            $wasDefault = $address->is_default;

            $address->delete();

            if ($wasDefault) {
                $this->promoteOldestAddress($user);
            }
        });
    }

    public function makeDefault(int $userId, int $addressId): Address
    {
        return DB::transaction(function () use ($userId, $addressId): Address {
            $user = $this->lockUser($userId);
            $address = $user->addresses()
                ->whereKey($addressId)
                ->lockForUpdate()
                ->firstOrFail();

            $user->addresses()
                ->whereKeyNot($address->id)
                ->update(['is_default' => false]);

            if (! $address->is_default) {
                $address->is_default = true;
                $address->save();
            }

            return $address->refresh();
        });
    }

    private function lockUser(int $userId): User
    {
        return User::query()
            ->whereKey($userId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function promoteOldestAddress(
        User $user,
        ?int $exceptAddressId = null
    ): void {
        $nextAddress = $this->oldestAddress($user, $exceptAddressId);

        if ($nextAddress && ! $nextAddress->is_default) {
            $nextAddress->is_default = true;
            $nextAddress->save();
        }
    }

    private function oldestAddress(
        User $user,
        ?int $exceptAddressId = null
    ): ?Address {
        return $user->addresses()
            ->when(
                $exceptAddressId !== null,
                fn ($query) => $query->whereKeyNot($exceptAddressId)
            )
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
    }
}
