<?php

namespace App\Http\Controllers\Api\V1\Vendor;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateOrderStatusRequest;
use App\Http\Requests\VendorOrderIndexRequest;
use App\Models\Order;
use App\Modules\Order\Services\OrderAccessService;
use App\Modules\Order\Services\OrderService;
use App\Modules\Order\Services\OrderStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function __construct(
        protected OrderService $orderService,
        protected OrderAccessService $orderAccessService,
        protected OrderStatusService $orderStatusService
    ) {}

    public function index(VendorOrderIndexRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $orders = $this->orderService->getVendorOrders(
            $request->user(),
            $this->orderAccessService,
            [
                'store_id' => $validated['store_id'] ?? null,
                'status' => $validated['status'] ?? null,
                'search' => $validated['search'] ?? null,
                'from_date' => $validated['from_date'] ?? null,
                'to_date' => $validated['to_date'] ?? null,
            ],
            (int) ($validated['per_page'] ?? 15)
        );

        $orders->through(fn (Order $order) => $this->summary($order));

        return response()->json([
            'success' => true,
            'message' => 'Store orders retrieved successfully.',
            'data' => $orders,
        ]);
    }

    public function show(Request $request, int $order): JsonResponse
    {
        $orderModel = Order::query()->findOrFail($order);
        abort_unless(
            $this->orderAccessService->canAccessStore(
                $request->user(),
                (int) $orderModel->store_id
            ),
            404
        );

        $orderModel = $this->orderService->getVendorOrderDetail($orderModel->id);

        return response()->json([
            'success' => true,
            'message' => 'Store order details retrieved successfully.',
            'data' => $this->details($orderModel),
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
            'data' => $this->details(
                $this->orderService->getVendorOrderDetail($updatedOrder->id)
            ),
        ]);
    }

    private function summary(Order $order): array
    {
        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status->value,
            'payment_status' => $order->payment_status->value,
            'pricing_status' => $order->pricing_status,
            'subtotal' => $order->subtotal,
            'grand_total' => $order->grand_total,
            'seller_settlement_amount' => $order->seller_settlement_amount,
            'seller_pricing' => $order->pricing_snapshot['seller'] ?? null,
            'store' => [
                'id' => $order->store_id,
                'name' => $order->store_name,
            ],
            'customer' => [
                'id' => $order->orderGroup->user->id,
                'name' => $order->orderGroup->user->name,
            ],
            'items_count' => $order->items->sum('quantity'),
            'items' => $order->items->map(fn ($item) => [
                'product_name' => $item->product_name,
                'variant_name' => $item->variant_name,
                'product_image' => $item->product_image,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'total' => $item->total,
            ])->values(),
            'created_at' => $order->created_at,
        ];
    }

    private function details(Order $order): array
    {
        return [
            ...$this->summary($order),
            'customer' => [
                'id' => $order->orderGroup->user->id,
                'name' => $order->orderGroup->user->name,
            ],
            'order_group' => [
                'order_group_number' => $order->orderGroup->order_group_number,
                'status' => $order->orderGroup->status,
                'payment_status' => $order->orderGroup->payment_status->value,
                'pricing_status' => $order->orderGroup->pricing_status,
                'seller_settlement_amount' => $order->orderGroup->seller_settlement_amount,
                'seller_pricing' => $order->orderGroup->pricing_snapshot['seller'] ?? null,
            ],
            'payment_method' => $order->payment_method,
            'shipping_method' => $order->shipping_method,
            'tracking_number' => $order->tracking_number,
            'shipping_address' => $order->shipping_address,
            'confirmed_at' => $order->confirmed_at,
            'processing_at' => $order->processing_at,
            'shipped_at' => $order->shipped_at,
            'delivered_at' => $order->delivered_at,
            'cancelled_at' => $order->cancelled_at,
            'items' => $order->items->map(fn ($item) => [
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
                'unit_weight' => $item->unit_weight,
                'total_weight' => $item->total_weight,
            ])->values(),
        ];
    }
}
