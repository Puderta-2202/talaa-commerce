<?php

namespace App\Modules\Order\Services;

use App\Models\Order;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class OrderService
{
    /**
     * Get orders belonging to a customer.
     */
    public function getCustomerOrders(
        int $userId,
        array $filters = [],
        int $perPage = 15
    ): LengthAwarePaginator {
        return Order::query()
            ->whereHas('orderGroup', function ($query) use ($userId) {
                $query->where('user_id', $userId);
            })
            ->with([
                'store:id,name',
                'items',
            ])
            ->when(
                ! empty($filters['status']),
                fn ($query) => $query->where('status', $filters['status'])
            )
            ->when(
                ! empty($filters['search']),
                function ($query) use ($filters) {
                    $query->where(
                        'order_number',
                        'ILIKE',
                        '%' . $filters['search'] . '%'
                    );
                }
            )
            ->latest()
            ->paginate($perPage);
    }

    /**
     * Get order detail.
     */
    public function getOrderDetail(int $orderId): Order
    {
        return Order::query()
            ->with([
                'orderGroup',
                'store:id,name',
                'items.product',
                'items.variant',
            ])
            ->findOrFail($orderId);
    }

    /**
     * Get orders belonging to a store.
     */
    public function getStoreOrders(
        int $storeId,
        array $filters = [],
        int $perPage = 15
    ): LengthAwarePaginator {
        return Order::query()
            ->where('store_id', $storeId)
            ->with([
                'orderGroup.user:id,name,email',
                'items',
            ])
            ->when(
                ! empty($filters['status']),
                fn ($query) => $query->where('status', $filters['status'])
            )
            ->latest()
            ->paginate($perPage);
    }
}
