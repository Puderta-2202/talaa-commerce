<?php

namespace App\Modules\Order\Services;

use App\Models\Order;
use App\Models\User;

class OrderAccessService
{
    /**
     * Check whether user can access all orders.
     */
    public function canViewAllOrders(User $user): bool
    {
        return $user->hasAnyRole([
            'super_admin',
            'admin',
            'staff',
        ]);
    }

    /**
     * Check whether user can access a specific store.
     */
    public function canAccessStore(User $user, int $storeId): bool
    {
        if ($this->canViewAllOrders($user)) {
            return true;
        }

        $store = \App\Models\Store::query()
            ->find($storeId);

        if (! $store) {
            return false;
        }

        $isOwner = (int) $store->owner_id === (int) $user->id;

        if ($isOwner) {
            return true;
        }

        return $store->members()
            ->where('user_id', $user->id)
            ->whereIn('role', ['manager', 'staff'])
            ->where('status', 'active')
            ->exists();
    }

    /**
     * Check whether user can access a specific order.
     */
    public function canAccessOrder(User $user, Order $order): bool
    {
        return $this->canAccessStore(
            $user,
            (int) $order->store_id
        );
    }
}
