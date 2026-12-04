<?php

namespace App\Modules\Order\Services;

use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\Payment;
use App\Models\User;
use App\Modules\Inventory\Services\InventoryService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderService
{
    public function getAdminOrders(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        return Order::query()
            ->when(
                ! empty($filters['status']),
                fn ($query) => $query->where('status', $filters['status'])
            )
            ->when(
                ! empty($filters['payment_status']),
                fn ($query) => $query->where('payment_status', $filters['payment_status'])
            )
            ->when(
                isset($filters['store_id']),
                fn ($query) => $query->where('store_id', $filters['store_id'])
            )
            ->when(
                isset($filters['customer_id']),
                fn ($query) => $query->whereHas(
                    'orderGroup',
                    fn ($groupQuery) => $groupQuery->where('user_id', $filters['customer_id'])
                )
            )
            ->when(
                ! empty($filters['search']),
                fn ($query) => $query->whereRaw(
                    'LOWER(order_number) LIKE ?',
                    ['%'.mb_strtolower($filters['search']).'%']
                )
            )
            ->when(
                ! empty($filters['from_date']),
                fn ($query) => $query->whereDate('created_at', '>=', $filters['from_date'])
            )
            ->when(
                ! empty($filters['to_date']),
                fn ($query) => $query->whereDate('created_at', '<=', $filters['to_date'])
            )
            ->with([
                'orderGroup:id,user_id,order_group_number,pricing_snapshot,seller_settlement_amount',
                'orderGroup.user:id,name',
                'store:id,name',
                'items:id,order_id,quantity',
            ])
            ->orderBy('created_at', ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc')
            ->orderBy('id', 'desc')
            ->paginate($perPage);
    }

    public function getAdminOrderDetail(int $orderId): Order
    {
        return Order::query()
            ->with([
                'orderGroup:id,user_id,order_group_number,status,payment_status,payment_method,payment_reference,paid_at,subtotal,discount_amount,shipping_amount,tax_amount,grand_total,billing_address,shipping_address,pricing_status,pricing_snapshot,seller_settlement_amount,created_at',
                'orderGroup.user:id,name,email',
                'orderGroup.orders:id,order_group_id,store_id,store_name,order_number,status,payment_status,grand_total,pricing_status,pricing_snapshot,seller_settlement_amount',
                'store:id,name,slug,email,phone',
                'items:id,order_id,product_name,product_sku,variant_name,variant_sku,variant_attributes,product_image,unit_price,quantity,discount_amount,tax_amount,subtotal,total,unit_weight,total_weight,pricing_snapshot',
                'payments.paymentMethod:id,code,name,type',
                'payments.transactions:id,payment_id,transaction_number,type,status,amount,processed_at,created_at',
                'payments.refunds:id,payment_id,refund_number,amount,reason,status,processed_at,created_at',
                'orderGroup.payments.paymentMethod:id,code,name,type',
                'orderGroup.payments.transactions:id,payment_id,transaction_number,type,status,amount,processed_at,created_at',
                'orderGroup.payments.refunds:id,payment_id,refund_number,amount,reason,status,processed_at,created_at',
            ])
            ->findOrFail($orderId);
    }

    public function getAdminOrderGroups(
        array $filters = [],
        int $perPage = 15
    ): LengthAwarePaginator {
        return OrderGroup::query()
            ->when(
                ! empty($filters['payment_status']),
                fn ($query) => $query->where('payment_status', $filters['payment_status'])
            )
            ->when(
                isset($filters['customer_id']),
                fn ($query) => $query->where('user_id', $filters['customer_id'])
            )
            ->when(
                ! empty($filters['from_date']),
                fn ($query) => $query->whereDate('created_at', '>=', $filters['from_date'])
            )
            ->when(
                ! empty($filters['to_date']),
                fn ($query) => $query->whereDate('created_at', '<=', $filters['to_date'])
            )
            ->with([
                'user:id,name,email',
                'orders:id,order_group_id,store_id,store_name,order_number,status,payment_status,payment_method,grand_total,pricing_snapshot,seller_settlement_amount',
            ])
            ->withCount('orders')
            ->orderBy('created_at', ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc')
            ->orderBy('id', 'desc')
            ->paginate($perPage);
    }

    public function getAdminOrderGroupDetail(int $orderGroupId): OrderGroup
    {
        return OrderGroup::query()
            ->with([
                'user:id,name,email',
                'orders:id,order_group_id,store_id,store_name,order_number,status,payment_status,payment_method,pricing_status,pricing_snapshot,seller_settlement_amount,subtotal,discount_amount,shipping_amount,tax_amount,grand_total,shipping_method,tracking_number,shipping_address,created_at',
                'orders.store:id,name,slug',
                'orders.items:id,order_id,product_name,product_sku,variant_name,variant_sku,variant_attributes,product_image,unit_price,quantity,discount_amount,tax_amount,subtotal,total,pricing_snapshot',
                'orders.payments.paymentMethod:id,code,name,type',
                'orders.payments.transactions:id,payment_id,transaction_number,type,status,amount,processed_at,created_at',
                'orders.payments.refunds:id,payment_id,refund_number,amount,reason,status,processed_at,created_at',
                'payments.paymentMethod:id,code,name,type',
                'payments.transactions:id,payment_id,transaction_number,type,status,amount,processed_at,created_at',
                'payments.refunds:id,payment_id,refund_number,amount,reason,status,processed_at,created_at',
            ])
            ->findOrFail($orderGroupId);
    }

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
                    $query->whereRaw(
                        'LOWER(order_number) LIKE ?',
                        ['%'.mb_strtolower($filters['search']).'%']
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
     * Get an order detail belonging to a customer.
     */
    public function getCustomerOrderDetail(int $userId, int $orderId): Order
    {
        return Order::query()
            ->whereKey($orderId)
            ->whereHas('orderGroup', fn ($query) => $query->where('user_id', $userId))
            ->with([
                'orderGroup:id,user_id,order_group_number,status,payment_status,subtotal,discount_amount,shipping_amount,tax_amount,grand_total,billing_address,shipping_address,pricing_status,pricing_snapshot,seller_settlement_amount,paid_at',
                'store:id,name',
                'items:id,order_id,product_name,product_sku,variant_name,variant_sku,variant_attributes,product_image,unit_price,quantity,discount_amount,tax_amount,subtotal,total,unit_weight,total_weight,pricing_snapshot',
            ])
            ->firstOrFail();
    }

    /**
     * Get orders belonging to stores accessible by the vendor.
     */
    public function getVendorOrders(
        User $user,
        OrderAccessService $accessService,
        array $filters = [],
        int $perPage = 15
    ): LengthAwarePaginator {
        $storeIds = $accessService->accessibleStoreIds($user);

        return Order::query()
            ->when(
                $storeIds !== null,
                fn ($query) => $query->whereIn('store_id', $storeIds)
            )
            ->when(
                isset($filters['store_id']),
                fn ($query) => $query->where('store_id', $filters['store_id'])
            )
            ->when(
                ! empty($filters['status']),
                fn ($query) => $query->where('status', $filters['status'])
            )
            ->when(
                ! empty($filters['search']),
                fn ($query) => $query->whereRaw(
                    'LOWER(order_number) LIKE ?',
                    ['%'.mb_strtolower($filters['search']).'%']
                )
            )
            ->when(
                ! empty($filters['from_date']),
                fn ($query) => $query->whereDate('created_at', '>=', $filters['from_date'])
            )
            ->when(
                ! empty($filters['to_date']),
                fn ($query) => $query->whereDate('created_at', '<=', $filters['to_date'])
            )
            ->with([
                'orderGroup.user:id,name',
                'store:id,name',
                'items:id,order_id,product_name,variant_name,product_image,quantity,unit_price,total',
            ])
            ->latest()
            ->paginate($perPage);
    }

    /**
     * Get a vendor order detail with only customer processing data.
     */
    public function getVendorOrderDetail(int $orderId): Order
    {
        return Order::query()
            ->with([
                'orderGroup:id,user_id,order_group_number,status,payment_status,pricing_status,pricing_snapshot,seller_settlement_amount',
                'orderGroup.user:id,name',
                'store:id,name',
                'items:id,order_id,product_name,product_sku,variant_name,variant_sku,variant_attributes,product_image,unit_price,quantity,discount_amount,tax_amount,subtotal,total,unit_weight,total_weight,pricing_snapshot',
            ])
            ->findOrFail($orderId);
    }

    /**
     * Change an accessible vendor order status under lock.
     */
    public function changeManagedOrderStatus(
        User $user,
        Order $order,
        OrderStatus $newStatus,
        OrderAccessService $accessService,
        OrderStatusService $statusService
    ): Order {
        return DB::transaction(function () use (
            $user,
            $order,
            $newStatus,
            $accessService,
            $statusService
        ) {
            $orderMetadata = Order::query()
                ->whereKey($order->id)
                ->firstOrFail(['id', 'order_group_id', 'store_id']);

            if (! $accessService->canAccessStore($user, (int) $orderMetadata->store_id)) {
                abort(404);
            }

            $orderGroup = OrderGroup::query()
                ->lockForUpdate()
                ->findOrFail($orderMetadata->order_group_id);
            $lockedOrder = Order::query()
                ->where('order_group_id', $orderGroup->id)
                ->lockForUpdate()
                ->findOrFail($order->id);

            $this->validateManagedStatusPayment($lockedOrder, $orderGroup, $newStatus);
            $this->validateManagedShipmentStatus($lockedOrder, $newStatus);

            if ($newStatus === OrderStatus::CANCELLED) {
                $this->releaseOrderReservations($lockedOrder, (int) $user->id);
                $this->failPendingCodPayment($lockedOrder);
            }

            $updatedOrder = $statusService->changeStatus($lockedOrder, $newStatus);

            if ($newStatus === OrderStatus::CANCELLED) {
                $this->syncCancelledOrderGroupStatus($orderGroup);
            }

            return $updatedOrder;
        });
    }

    public function changeVendorOrderStatus(
        User $user,
        Order $order,
        OrderStatus $newStatus,
        OrderAccessService $accessService,
        OrderStatusService $statusService
    ): Order {
        return $this->changeManagedOrderStatus(
            $user,
            $order,
            $newStatus,
            $accessService,
            $statusService
        );
    }

    private function validateManagedStatusPayment(
        Order $order,
        OrderGroup $orderGroup,
        OrderStatus $newStatus
    ): void {
        if ($order->status === $newStatus) {
            return;
        }

        if ($newStatus === OrderStatus::CANCELLED) {
            $cancellableStatuses = [
                OrderPaymentStatus::UNPAID,
                OrderPaymentStatus::FAILED,
                OrderPaymentStatus::EXPIRED,
            ];
            $isUncollectedCod = $order->payment_method === 'cod'
                && $order->payment_status === OrderPaymentStatus::PENDING
                && in_array($orderGroup->payment_status, [
                    OrderPaymentStatus::UNPAID,
                    OrderPaymentStatus::PENDING,
                ], true);

            if (
                (
                    ! in_array($order->payment_status, $cancellableStatuses, true)
                    || ! in_array($orderGroup->payment_status, $cancellableStatuses, true)
                ) && ! $isUncollectedCod
            ) {
                throw ValidationException::withMessages([
                    'payment_status' => 'Orders with pending, paid, or refunded payments cannot be cancelled. Use the refund process where applicable.',
                ]);
            }

            return;
        }

        if ($newStatus === OrderStatus::CONFIRMED || $newStatus === OrderStatus::PROCESSING
            || $newStatus === OrderStatus::SHIPPED || $newStatus === OrderStatus::DELIVERED
            || $newStatus === OrderStatus::COMPLETED) {
            $isCod = $order->payment_method === 'cod'
                || $orderGroup->payment_method === 'cod';

            if ($isCod) {
                $validCodStatuses = $newStatus === OrderStatus::COMPLETED
                    ? [OrderPaymentStatus::PAID]
                    : [OrderPaymentStatus::PENDING, OrderPaymentStatus::PAID];

                if (! in_array($order->payment_status, $validCodStatuses, true)) {
                    throw ValidationException::withMessages([
                        'payment_status' => 'A COD payment must be initialized before this order can be processed.',
                    ]);
                }

                return;
            }

            if ($order->payment_status !== OrderPaymentStatus::PAID) {
                throw ValidationException::withMessages([
                    'payment_status' => 'Payment must be completed before this order can be confirmed or processed.',
                ]);
            }
        }
    }

    private function validateManagedShipmentStatus(Order $order, OrderStatus $newStatus): void
    {
        if (! in_array($newStatus, [
            OrderStatus::CANCELLED,
            OrderStatus::SHIPPED,
            OrderStatus::DELIVERED,
        ], true)) {
            return;
        }

        $shipment = $order->shipment()->first();

        if ($newStatus === OrderStatus::CANCELLED && $shipment) {
            throw ValidationException::withMessages([
                'shipment' => 'An order cannot be cancelled after shipment processing has started.',
            ]);
        }

        if (
            $newStatus === OrderStatus::SHIPPED
            && (! $shipment || ! in_array($shipment->status, [
                'shipped',
                'in_transit',
                'delivered',
                'returned',
            ], true))
        ) {
            throw ValidationException::withMessages([
                'shipment' => 'Create and dispatch the shipment before marking the order as shipped.',
            ]);
        }

        if ($newStatus === OrderStatus::DELIVERED && (! $shipment || $shipment->status !== 'delivered')) {
            throw ValidationException::withMessages([
                'shipment' => 'Update the shipment tracking status to delivered first.',
            ]);
        }
    }

    private function syncCancelledOrderGroupStatus(OrderGroup $orderGroup): void
    {
        $orders = Order::query()
            ->where('order_group_id', $orderGroup->id)
            ->lockForUpdate()
            ->get(['id', 'status']);

        if ($orders->every(
            fn (Order $groupOrder) => $groupOrder->status === OrderStatus::CANCELLED
        )) {
            $orderGroup->update(['status' => OrderStatus::CANCELLED->value]);
        }
    }

    private function releaseOrderReservations(Order $order, int $userId): void
    {
        $reservations = InventoryMovement::query()
            ->where('reference_type', 'order')
            ->where('reference_id', $order->id)
            ->where('type', 'reservation')
            ->orderBy('inventory_id')
            ->get()
            ->groupBy('inventory_id');

        foreach ($reservations as $inventoryId => $movements) {
            $reserved = $movements->sum('quantity');
            $released = InventoryMovement::query()
                ->where('reference_type', 'order')
                ->where('reference_id', $order->id)
                ->where('inventory_id', $inventoryId)
                ->where('type', 'release')
                ->sum('quantity');
            $remaining = $reserved - $released;

            if ($remaining > 0) {
                app(InventoryService::class)->releaseStock(
                    (int) $inventoryId,
                    $remaining,
                    'Release reservation for cancelled order '.$order->order_number,
                    $userId,
                    'order',
                    $order->id
                );
            }
        }
    }

    private function failPendingCodPayment(Order $order): void
    {
        $pendingCodPayments = Payment::query()
            ->where('order_id', $order->id)
            ->where('status', PaymentStatus::PENDING->value)
            ->whereHas('paymentMethod', fn ($query) => $query->where('code', 'cod'));

        if ($pendingCodPayments->exists()) {
            $pendingCodPayments->update(['status' => PaymentStatus::FAILED->value]);
            $order->update(['payment_status' => OrderPaymentStatus::FAILED]);
        }
    }

    /**
     * Cancel an unpaid customer order and synchronize its order group.
     */
    public function cancelCustomerOrder(int $userId, int $orderId): Order
    {
        return DB::transaction(function () use ($userId, $orderId) {
            $orderGroupId = Order::query()
                ->whereKey($orderId)
                ->value('order_group_id');

            if ($orderGroupId === null) {
                abort(404);
            }

            $orderGroup = OrderGroup::query()
                ->lockForUpdate()
                ->findOrFail($orderGroupId);

            if ((int) $orderGroup->user_id !== $userId) {
                abort(404);
            }

            $order = Order::query()
                ->whereKey($orderId)
                ->where('order_group_id', $orderGroup->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($order->shipment()->exists()) {
                throw ValidationException::withMessages([
                    'shipment' => 'This order cannot be cancelled after shipment processing has started.',
                ]);
            }

            if (! in_array($order->status, [
                OrderStatus::PENDING,
                OrderStatus::CONFIRMED,
                OrderStatus::PROCESSING,
            ], true)) {
                throw ValidationException::withMessages([
                    'order' => 'This order can no longer be cancelled.',
                ]);
            }

            $cancellablePaymentStatuses = [
                OrderPaymentStatus::UNPAID,
                OrderPaymentStatus::FAILED,
                OrderPaymentStatus::EXPIRED,
            ];
            $isUncollectedCod = $order->payment_method === 'cod'
                && $order->payment_status === OrderPaymentStatus::PENDING
                && in_array($orderGroup->payment_status, [
                    OrderPaymentStatus::UNPAID,
                    OrderPaymentStatus::PENDING,
                ], true);

            if (
                (
                    ! in_array($order->payment_status, $cancellablePaymentStatuses, true)
                    || ! in_array($orderGroup->payment_status, $cancellablePaymentStatuses, true)
                ) && ! $isUncollectedCod
            ) {
                throw ValidationException::withMessages([
                    'payment_status' => 'Orders with pending, paid, or refunded payments cannot be cancelled through this endpoint. Use the refund process where applicable.',
                ]);
            }

            $this->releaseOrderReservations($order, $userId);
            $this->failPendingCodPayment($order);

            app(OrderStatusService::class)->changeStatus(
                $order,
                OrderStatus::CANCELLED
            );

            $this->syncCancelledOrderGroupStatus($orderGroup);

            return $this->getCustomerOrderDetail($userId, $orderId);
        });
    }

    /**
     * Get orders belonging to a store.
     */
}
