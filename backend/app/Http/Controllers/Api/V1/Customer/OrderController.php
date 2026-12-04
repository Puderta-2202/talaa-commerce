<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Controllers\Controller;
use App\Http\Requests\CustomerOrderIndexRequest;
use App\Models\Order;
use App\Modules\Order\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function __construct(
        protected OrderService $orderService
    ) {}

    public function index(CustomerOrderIndexRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $orders = $this->orderService->getCustomerOrders(
            (int) $request->user()->id,
            [
                'status' => $validated['status'] ?? null,
                'search' => $validated['search'] ?? null,
            ],
            (int) ($validated['per_page'] ?? 15)
        );

        $orders->through(fn (Order $order) => $this->summary($order));

        return response()->json([
            'success' => true,
            'message' => 'Orders retrieved successfully.',
            'data' => $orders,
        ]);
    }

    public function show(Request $request, int $order): JsonResponse
    {
        $customerOrder = $this->orderService->getCustomerOrderDetail(
            (int) $request->user()->id,
            $order
        );

        return response()->json([
            'success' => true,
            'message' => 'Order details retrieved successfully.',
            'data' => $this->details($customerOrder),
        ]);
    }

    public function cancel(Request $request, int $order): JsonResponse
    {
        $customerOrder = $this->orderService->cancelCustomerOrder(
            (int) $request->user()->id,
            $order
        );

        return response()->json([
            'success' => true,
            'message' => 'Order cancelled successfully.',
            'data' => $this->details($customerOrder),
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
            'discount_amount' => $order->discount_amount,
            'shipping_amount' => $order->shipping_amount,
            'tax_amount' => $order->tax_amount,
            'grand_total' => $order->grand_total,
            'buyer_pricing' => $this->buyerPricing($order->pricing_snapshot),
            'store' => [
                'id' => $order->store?->id,
                'name' => $order->store_name,
            ],
            'items_count' => $order->items->sum('quantity'),
            'items' => $order->items->map(fn ($item) => [
                'product_name' => $item->product_name,
                'variant_name' => $item->variant_name,
                'product_image' => $item->product_image,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'total' => $item->total,
                'buyer_pricing' => $this->buyerPricing($item->pricing_snapshot),
            ])->values(),
            'created_at' => $order->created_at,
        ];
    }

    private function details(Order $order): array
    {
        return [
            ...$this->summary($order),
            'order_group' => [
                'id' => $order->orderGroup->id,
                'order_group_number' => $order->orderGroup->order_group_number,
                'status' => $order->orderGroup->status,
                'payment_status' => $order->orderGroup->payment_status->value,
                'pricing_status' => $order->orderGroup->pricing_status,
                'subtotal' => $order->orderGroup->subtotal,
                'discount_amount' => $order->orderGroup->discount_amount,
                'shipping_amount' => $order->orderGroup->shipping_amount,
                'tax_amount' => $order->orderGroup->tax_amount,
                'grand_total' => $order->orderGroup->grand_total,
                'voucher' => $order->orderGroup->pricing_snapshot['voucher'] ?? null,
                'buyer_pricing' => $this->buyerPricing($order->orderGroup->pricing_snapshot),
                'billing_address' => $order->orderGroup->billing_address,
                'shipping_address' => $order->orderGroup->shipping_address,
                'paid_at' => $order->orderGroup->paid_at,
            ],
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
                'buyer_pricing' => $this->buyerPricing($item->pricing_snapshot),
                'unit_weight' => $item->unit_weight,
                'total_weight' => $item->total_weight,
            ])->values(),
        ];
    }

    private function buyerPricing(?array $snapshot): ?array
    {
        if ($snapshot === null) {
            return null;
        }

        if (isset($snapshot['buyer'])) {
            return [
                ...$snapshot['buyer'],
                'voucher' => $snapshot['voucher'] ?? null,
            ];
        }

        return [
            'currency' => $snapshot['currency'] ?? 'IDR',
            'arithmetic_unit' => $snapshot['arithmetic_unit'] ?? 'one_hundredth_idr',
            'gross_subtotal_minor' => $snapshot['gross_subtotal_minor'] ?? null,
            'seller_discount_minor' => $snapshot['seller_discount_minor'] ?? null,
            'store_voucher_minor' => $snapshot['store_voucher_minor'] ?? null,
            'platform_voucher_minor' => $snapshot['platform_voucher_minor'] ?? null,
            'seller_promotion_minor' => $snapshot['seller_promotion_minor'] ?? 0,
            'platform_promotion_minor' => $snapshot['platform_promotion_minor'] ?? 0,
            'total_discount_minor' => $snapshot['total_discount_minor'] ?? null,
            'product_subtotal_minor' => $snapshot['buyer_product_amount_minor'] ?? null,
            'service_fee_minor' => $snapshot['buyer_service_fee_minor'] ?? null,
            'fixed_fee_minor' => $snapshot['buyer_fixed_fee_minor'] ?? null,
            'subtotal_before_tax_minor' => $snapshot['buyer_subtotal_minor'] ?? null,
            'tax_minor' => $snapshot['tax_minor'] ?? null,
            'tax_status' => $snapshot['tax_status'] ?? null,
            'voucher' => $snapshot['voucher'] ?? null,
        ];
    }
}
