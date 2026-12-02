<?php

namespace App\Modules\Order\Services;

use App\Models\Order;
use App\Models\Store;
use App\Models\User;

class OrderAccessService
{
    /**
     * Check whether user can access all orders.
     */
    public function canViewAllOrders(User $user): bool
    {
        foreach (['super_admin', 'admin', 'staff'] as $role) {
            if ($user->hasRole($role)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether user can access a specific store.
     */
    public function canAccessStore(User $user, int $storeId): bool
    {
        if ($this->canViewAllOrders($user)) {
            return true;
        }

        $store = Store::query()->find($storeId);

        if (! $store) {
            return false;
        }

        if ((int) $store->owner_id === (int) $user->id) {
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
        // Customer can access their own order.
        $isCustomer = $order->orderGroup()
            ->where('user_id', $user->id)
            ->exists();

        if ($isCustomer) {
            return true;
        }

        // Admin, staff, and authorized store members.
        return $this->canAccessStore(
            $user,
            (int) $order->store_id
        );
    }
}
