<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Controllers\Controller;
use App\Http\Requests\CompleteCheckoutRequest;
use App\Models\OrderGroup;
use App\Modules\Checkout\Services\OrderCreationService;
use Illuminate\Http\JsonResponse;

class OrderCreationController extends Controller
{
    public function __construct(
        protected OrderCreationService $orderCreationService
    ) {}

    public function complete(CompleteCheckoutRequest $request): JsonResponse
    {
        $data = $request->validated();
        $result = $this->orderCreationService->complete(
            (int) $request->user()->id,
            isset($data['address_id']) ? (int) $data['address_id'] : null,
            (int) $data['payment_method_id'],
            $data['idempotency_key'],
            $data['shipping_method_ids'],
            $data['voucher_code'] ?? null
        );

        return response()->json([
            'success' => true,
            'message' => $result['replayed']
                ? 'The existing checkout result was returned.'
                : 'Orders created with server-calculated shipping amounts.',
            'data' => $this->presentOrderGroup($result['order_group']),
            'idempotent_replay' => $result['replayed'],
        ], $result['replayed'] ? 200 : 201);
    }

    private function presentOrderGroup(OrderGroup $orderGroup): array
    {
        return [
            'id' => $orderGroup->id,
            'order_group_number' => $orderGroup->order_group_number,
            'status' => $orderGroup->status,
            'pricing_status' => $orderGroup->pricing_status,
            'payment_status' => $orderGroup->payment_status->value,
            'payment_method' => $orderGroup->payment_method,
            'subtotal' => $orderGroup->subtotal,
            'discount_amount' => $orderGroup->discount_amount,
            'shipping_amount' => $orderGroup->shipping_amount,
            'tax_amount' => $orderGroup->tax_amount,
            'grand_total' => $orderGroup->grand_total,
            'voucher' => $orderGroup->pricing_snapshot['voucher'] ?? null,
            'buyer_pricing' => $this->buyerPricing($orderGroup->pricing_snapshot),
            'shipping_address' => $orderGroup->shipping_address,
            'orders' => $orderGroup->orders->map(fn ($order) => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'store_id' => $order->store_id,
                'store_name' => $order->store_name,
                'status' => $order->status->value,
                'pricing_status' => $order->pricing_status,
                'payment_status' => $order->payment_status->value,
                'subtotal' => $order->subtotal,
                'shipping_amount' => $order->shipping_amount,
                'shipping_method' => $order->shipping_method,
                'tax_amount' => $order->tax_amount,
                'grand_total' => $order->grand_total,
                'voucher' => $order->pricing_snapshot['voucher'] ?? null,
                'buyer_pricing' => $this->buyerPricing($order->pricing_snapshot),
                'seller_settlement_amount' => $order->seller_settlement_amount,
                'shipping_address' => $order->shipping_address,
                'items' => $order->items->map(fn ($item) => [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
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
                ])->values(),
            ])->values(),
            'payment' => null,
            'payment_status_note' => $orderGroup->grand_total === null
                ? 'Payment cannot be initiated because one or more pricing components are not configured.'
                : 'Payment has not been marked paid; no external payment confirmation was received.',
            'created_at' => $orderGroup->created_at,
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
                'shipping' => $snapshot['shipping'] ?? null,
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
