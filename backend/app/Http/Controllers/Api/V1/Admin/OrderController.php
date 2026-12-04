<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminOrderGroupIndexRequest;
use App\Http\Requests\AdminOrderIndexRequest;
use App\Http\Requests\UpdateOrderStatusRequest;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Modules\Order\Services\OrderAccessService;
use App\Modules\Order\Services\OrderService;
use App\Modules\Order\Services\OrderStatusService;
use Illuminate\Http\JsonResponse;

class OrderController extends Controller
{
    public function __construct(
        protected OrderService $orderService,
        protected OrderAccessService $orderAccessService,
        protected OrderStatusService $orderStatusService
    ) {}

    public function index(AdminOrderIndexRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $orders = $this->orderService->getAdminOrders(
            $validated,
            (int) ($validated['per_page'] ?? 15)
        );
        $orders->through(fn (Order $order) => $this->orderSummary($order));

        return response()->json([
            'success' => true,
            'message' => 'Orders retrieved successfully.',
            'data' => $orders,
        ]);
    }

    public function show(int $order): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Order details retrieved successfully.',
            'data' => $this->orderDetails(
                $this->orderService->getAdminOrderDetail($order)
            ),
        ]);
    }

    public function updateStatus(
        UpdateOrderStatusRequest $request,
        int $order
    ): JsonResponse {
        $orderModel = Order::query()->findOrFail($order);
        $updatedOrder = $this->orderService->changeManagedOrderStatus(
            $request->user(),
            $orderModel,
            OrderStatus::from($request->validated('status')),
            $this->orderAccessService,
            $this->orderStatusService
        );

        return response()->json([
            'success' => true,
            'message' => 'Order status updated successfully.',
            'data' => $this->orderDetails(
                $this->orderService->getAdminOrderDetail($updatedOrder->id)
            ),
        ]);
    }

    public function orderGroups(AdminOrderGroupIndexRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $groups = $this->orderService->getAdminOrderGroups(
            $validated,
            (int) ($validated['per_page'] ?? 15)
        );
        $groups->through(fn (OrderGroup $group) => $this->orderGroupSummary($group));

        return response()->json([
            'success' => true,
            'message' => 'Order groups retrieved successfully.',
            'data' => $groups,
        ]);
    }

    public function showOrderGroup(int $orderGroup): JsonResponse
    {
        $group = $this->orderService->getAdminOrderGroupDetail($orderGroup);

        return response()->json([
            'success' => true,
            'message' => 'Order group details retrieved successfully.',
            'data' => [
                ...$this->orderGroupSummary($group),
                'subtotal' => $group->subtotal,
                'discount_amount' => $group->discount_amount,
                'shipping_amount' => $group->shipping_amount,
                'tax_amount' => $group->tax_amount,
                'seller_settlement_amount' => $group->seller_settlement_amount,
                'pricing_snapshot' => $group->pricing_snapshot,
                'billing_address' => $group->billing_address,
                'shipping_address' => $group->shipping_address,
                'paid_at' => $group->paid_at,
                'orders' => $group->orders->map(fn (Order $order) => [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'store' => [
                        'id' => $order->store_id,
                        'name' => $order->store_name,
                    ],
                    'status' => $order->status->value,
                    'payment_status' => $order->payment_status->value,
                    'payment_method' => $order->payment_method,
                    'subtotal' => $order->subtotal,
                    'grand_total' => $order->grand_total,
                    'seller_settlement_amount' => $order->seller_settlement_amount,
                    'pricing_snapshot' => $order->pricing_snapshot,
                    'pricing_status' => $order->pricing_status,
                    'created_at' => $order->created_at,
                    'shipping_method' => $order->shipping_method,
                    'tracking_number' => $order->tracking_number,
                    'shipping_address' => $order->shipping_address,
                    'items' => $order->items->map(fn ($item) => $this->itemDetails($item))->values(),
                    'payments' => $order->payments->map(
                        fn (Payment $payment) => $this->paymentDetails($payment)
                    )->values(),
                ])->values(),
                'payments' => $group->payments->map(
                    fn (Payment $payment) => $this->paymentDetails($payment)
                )->values(),
            ],
        ]);
    }

    private function orderSummary(Order $order): array
    {
        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'order_group_number' => $order->orderGroup?->order_group_number,
            'customer' => [
                'id' => $order->orderGroup?->user?->id,
                'name' => $order->orderGroup?->user?->name,
            ],
            'store' => [
                'id' => $order->store_id,
                'name' => $order->store_name,
            ],
            'items_count' => $order->items->sum('quantity'),
            'payment_method' => $order->payment_method,
            'grand_total' => $order->grand_total,
            'seller_settlement_amount' => $order->seller_settlement_amount,
            'pricing_snapshot' => $order->pricing_snapshot,
            'status' => $order->status->value,
            'payment_status' => $order->payment_status->value,
            'payment_method' => $order->payment_method
                ?? $order->orderGroup?->payment_method,
            'created_at' => $order->created_at,
        ];
    }

    private function orderDetails(Order $order): array
    {
        return [
            ...$this->orderSummary($order),
            'store' => [
                'id' => $order->store->id,
                'name' => $order->store_name,
                'slug' => $order->store->slug,
                'email' => $order->store->email,
                'phone' => $order->store->phone,
            ],
            'customer' => [
                'id' => $order->orderGroup->user->id,
                'name' => $order->orderGroup->user->name,
                'email' => $order->orderGroup->user->email,
            ],
            'order_group' => [
                'id' => $order->orderGroup->id,
                'order_group_number' => $order->orderGroup->order_group_number,
                'status' => $order->orderGroup->status,
                'payment_status' => $order->orderGroup->payment_status->value,
                'pricing_status' => $order->orderGroup->pricing_status,
                'payment_method' => $order->orderGroup->payment_method,
                'subtotal' => $order->orderGroup->subtotal,
                'discount_amount' => $order->orderGroup->discount_amount,
                'shipping_amount' => $order->orderGroup->shipping_amount,
                'tax_amount' => $order->orderGroup->tax_amount,
                'grand_total' => $order->orderGroup->grand_total,
                'seller_settlement_amount' => $order->orderGroup->seller_settlement_amount,
                'pricing_snapshot' => $order->orderGroup->pricing_snapshot,
                'billing_address' => $order->orderGroup->billing_address,
                'shipping_address' => $order->orderGroup->shipping_address,
                'paid_at' => $order->orderGroup->paid_at,
            ],
            'subtotal' => $order->subtotal,
            'discount_amount' => $order->discount_amount,
            'shipping_amount' => $order->shipping_amount,
            'tax_amount' => $order->tax_amount,
            'seller_settlement_amount' => $order->seller_settlement_amount,
            'pricing_snapshot' => $order->pricing_snapshot,
            'shipping_method' => $order->shipping_method,
            'tracking_number' => $order->tracking_number,
            'shipping_address' => $order->shipping_address,
            'notes' => $order->notes,
            'status_timestamps' => [
                'confirmed_at' => $order->confirmed_at,
                'processing_at' => $order->processing_at,
                'shipped_at' => $order->shipped_at,
                'delivered_at' => $order->delivered_at,
                'cancelled_at' => $order->cancelled_at,
            ],
            'items' => $order->items->map(
                fn ($item) => $this->itemDetails($item)
            )->values(),
            'payments' => $order->payments->map(
                fn (Payment $payment) => $this->paymentDetails($payment)
            )->values(),
            'order_group_orders' => $order->orderGroup->orders->map(fn (Order $groupOrder) => [
                'id' => $groupOrder->id,
                'order_number' => $groupOrder->order_number,
                'store_id' => $groupOrder->store_id,
                'store_name' => $groupOrder->store_name,
                'status' => $groupOrder->status->value,
                'payment_status' => $groupOrder->payment_status->value,
                'grand_total' => $groupOrder->grand_total,
                'pricing_status' => $groupOrder->pricing_status,
            ])->values(),
        ];
    }

    private function orderGroupSummary(OrderGroup $group): array
    {
        return [
            'id' => $group->id,
            'order_group_number' => $group->order_group_number,
            'customer' => [
                'id' => $group->user->id,
                'name' => $group->user->name,
                'email' => $group->user->email,
            ],
            'grand_total' => $group->grand_total,
            'seller_settlement_amount' => $group->seller_settlement_amount,
            'pricing_snapshot' => $group->pricing_snapshot,
            'pricing_status' => $group->pricing_status,
            'payment_method' => $group->payment_method,
            'payment_status' => $group->payment_status->value,
            'status' => $group->status,
            'orders_count' => $group->orders_count ?? $group->orders->count(),
            'orders' => $group->orders->map(fn (Order $order) => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'store_id' => $order->store_id,
                'store_name' => $order->store_name,
                'grand_total' => $order->grand_total,
                'seller_settlement_amount' => $order->seller_settlement_amount,
                'pricing_snapshot' => $order->pricing_snapshot,
                'status' => $order->status->value,
                'payment_status' => $order->payment_status->value,
            ])->values(),
            'created_at' => $group->created_at,
        ];
    }

    private function itemDetails(OrderItem $item): array
    {
        return [
            'product_name' => $item->product_name,
            'product_sku' => $item->product_sku,
            'variant_name' => $item->variant_name,
            'variant_sku' => $item->variant_sku,
            'variant_attributes' => $item->variant_attributes,
            'product_image' => $item->product_image,
            'unit_price' => $item->unit_price,
            'quantity' => $item->quantity,
            'discount_amount' => $item->discount_amount,
            'tax_amount' => $item->tax_amount,
            'subtotal' => $item->subtotal,
            'total' => $item->total,
            'pricing_snapshot' => $item->pricing_snapshot,
            'unit_weight' => $item->unit_weight,
            'total_weight' => $item->total_weight,
        ];
    }

    private function paymentDetails(Payment $payment): array
    {
        return [
            'id' => $payment->id,
            'payment_number' => $payment->payment_number,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'status' => $payment->status->value,
            'payment_method' => $payment->paymentMethod ? [
                'code' => $payment->paymentMethod->code,
                'name' => $payment->paymentMethod->name,
                'type' => $payment->paymentMethod->type,
            ] : null,
            'expires_at' => $payment->expires_at,
            'paid_at' => $payment->paid_at,
            'transactions' => $payment->transactions->map(fn ($transaction) => [
                'transaction_number' => $transaction->transaction_number,
                'type' => $transaction->type,
                'status' => $transaction->status->value,
                'amount' => $transaction->amount,
                'processed_at' => $transaction->processed_at,
                'created_at' => $transaction->created_at,
            ])->values(),
            'refunds' => $payment->refunds->map(fn ($refund) => [
                'refund_number' => $refund->refund_number,
                'amount' => $refund->amount,
                'reason' => $refund->reason,
                'status' => $refund->status->value,
                'processed_at' => $refund->processed_at,
                'created_at' => $refund->created_at,
            ])->values(),
        ];
    }
}
