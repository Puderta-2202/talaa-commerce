<?php

namespace App\Modules\Checkout\Services;

use App\Models\Address;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Inventory;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Modules\Shipping\Services\ShippingQuoteService;
use App\Modules\Voucher\Services\VoucherService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CheckoutService
{
    public function __construct(
        private readonly ShippingQuoteService $shippingQuoteService,
        private readonly PricingEngine $pricingEngine,
        private readonly VoucherService $voucherService
    ) {}

    public function preview(
        int $userId,
        ?int $addressId = null,
        array $shippingMethodIds = [],
        ?string $voucherCode = null
    ): array {
        return DB::transaction(function () use (
            $userId,
            $addressId,
            $shippingMethodIds,
            $voucherCode
        ): array {
            $cart = Cart::query()
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            if (! $cart) {
                throw ValidationException::withMessages([
                    'cart' => 'Your cart is empty.',
                ]);
            }

            $cartItems = CartItem::query()
                ->where('cart_id', $cart->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($cartItems->isEmpty()) {
                throw ValidationException::withMessages([
                    'cart' => 'Your cart is empty.',
                ]);
            }

            $address = $this->resolveAddress($userId, $addressId);
            $storeGroups = [];
            $unavailableItems = [];
            $subtotalCents = 0;
            $availableQuantityCount = 0;
            $pricingItems = collect();

            foreach ($cartItems as $cartItem) {
                $item = $this->validateCartItem($cartItem);

                if (! $item['is_available']) {
                    $unavailableItems[] = $item;

                    continue;
                }

                $storeId = (int) $item['store']['id'];
                $storeKey = (string) $storeId;

                if (! isset($storeGroups[$storeKey])) {
                    $storeGroups[$storeKey] = [
                        'store' => $item['store'],
                        'items' => [],
                        '_shipping_items' => [],
                        '_subtotal_cents' => 0,
                    ];
                }

                $lineSubtotalCents = $this->priceToCents($item['unit_price'])
                    * $item['quantity'];
                $item['subtotal'] = $this->centsToPrice($lineSubtotalCents);
                $pricingItems->push([
                    'cart_item_id' => (int) $item['cart_item_id'],
                    'product' => $item['pricing_product'],
                    'store_id' => $storeId,
                    'quantity' => (int) $item['quantity'],
                    'subtotal_cents' => $lineSubtotalCents,
                    'unit_price' => (string) $item['unit_price'],
                ]);
                unset($item['pricing_product']);
                $storeGroups[$storeKey]['items'][] = $item;
                $storeGroups[$storeKey]['_shipping_items'][] = [
                    'quantity' => $item['quantity'],
                    'weight' => $item['shipping_weight'],
                ];
                $storeGroups[$storeKey]['_subtotal_cents'] += $lineSubtotalCents;
                $subtotalCents += $lineSubtotalCents;
                $availableQuantityCount += $item['quantity'];
            }

            $shippingInputs = [];
            foreach ($storeGroups as $storeId => $storeGroup) {
                $shippingInputs[] = [
                    'store_id' => (int) $storeId,
                    'items' => $storeGroup['_shipping_items'],
                ];
            }
            $shippingQuotes = collect(
                $this->shippingQuoteService->quoteForStores($address, $shippingInputs)
            )->keyBy('store_id');
            $selectedShipping = [];
            $stores = [];
            foreach ($storeGroups as $storeGroup) {
                $storeId = (int) $storeGroup['store']['id'];
                $shipping = $shippingQuotes->get($storeId);
                $selectedMethodId = $shippingMethodIds[$storeId] ?? null;
                $selectedMethod = collect($shipping['methods'] ?? [])
                    ->first(fn (array $method): bool => (int) $method['shipping_method_id'] === (int) $selectedMethodId);
                if ($selectedMethod) {
                    $selectedShipping[$storeId] = $selectedMethod;
                }

                $stores[] = [
                    'store' => $storeGroup['store'],
                    'items' => $storeGroup['items'],
                    'subtotal' => $this->centsToPrice($storeGroup['_subtotal_cents']),
                    'shipping' => [
                        'amount' => $selectedMethod['amount'] ?? null,
                        'status' => $selectedMethod
                            ? 'selected'
                            : ($shipping['status'] ?? 'unavailable'),
                        'reason' => $shipping['reason'] ?? null,
                        'methods' => $shipping['methods'] ?? [],
                        'selected_method' => $selectedMethod,
                    ],
                    'discount' => [
                        'amount' => '0.00',
                        'status' => 'not_configured',
                    ],
                    'tax' => [
                        'amount' => null,
                        'status' => 'not_calculated',
                    ],
                ];
            }

            $subtotal = $this->centsToPrice($subtotalCents);
            $selectedShippingCents = $this->shippingQuoteService->sumQuoteAmounts(
                array_map(
                    fn (array $method): array => ['amount_minor' => (int) $method['amount_minor']],
                    $selectedShipping
                )
            );
            $hasShippingSelection = count($selectedShipping) === count($stores);
            $hasAvailableShipping = count($stores) > 0
                && collect($shippingQuotes)->every(
                    fn (array $quote): bool => $quote['status'] === 'available'
                );
            $paymentMethods = PaymentMethod::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->lockForUpdate()
                ->get(['id', 'code', 'name', 'type'])
                ->map(fn (PaymentMethod $method): array => [
                    'id' => $method->id,
                    'code' => $method->code,
                    'name' => $method->name,
                    'type' => $method->type,
                ])
                ->values()
                ->all();

            $pricing = null;
            if ($voucherCode !== null && trim($voucherCode) !== '') {
                $voucher = $this->voucherService->prepareForCheckout(
                    $voucherCode,
                    $userId,
                    $pricingItems,
                    false
                );
                $pricing = $this->pricingEngine->priceItems($pricingItems, $voucher);
                $pricedItems = $pricing['items']->keyBy('cart_item_id');
                $storeDiscounts = $pricing['items']->groupBy('store_id');

                foreach ($stores as &$storePreview) {
                    $storeId = (int) $storePreview['store']['id'];
                    $storePricingItems = $storeDiscounts->get($storeId, collect());
                    $storeTotals = $this->sumPricingItems($storePricingItems);
                    $storePreview['discount'] = [
                        'amount' => $this->centsToPrice($storeTotals['total_discount_minor']),
                        'status' => $storeTotals['total_discount_minor'] > 0 ? 'applied' : 'none',
                        'seller_funded_minor' => $storeTotals['seller_discount_minor']
                            + $storeTotals['store_voucher_minor']
                            + $storeTotals['seller_promotion_minor'],
                        'platform_funded_minor' => $storeTotals['platform_voucher_minor']
                            + $storeTotals['platform_promotion_minor'],
                        'voucher' => $this->voucherSnapshotForItems($storePricingItems),
                    ];
                    $storePreview['tax'] = [
                        'amount' => $storeTotals['tax_minor'] === null
                            ? null
                            : $this->centsToPrice($storeTotals['tax_minor']),
                        'status' => $storeTotals['tax_minor'] === null
                            ? 'not_configured'
                            : 'calculated',
                    ];
                    $storePreview['items'] = collect($storePreview['items'])
                        ->map(function (array $cartItem) use ($pricedItems): array {
                            $pricedItem = $pricedItems->get((int) $cartItem['cart_item_id']);
                            if (! $pricedItem) {
                                return $cartItem;
                            }

                            $cartItem['discount_amount'] = $pricedItem['discount_amount'];
                            $cartItem['pricing'] = $pricedItem['pricing_snapshot'];

                            return $cartItem;
                        })
                        ->values()
                        ->all();
                }
                unset($storePreview);
            }

            return [
                'currency' => 'IDR',
                'shipping_address' => $this->presentAddress($address),
                'stores' => $stores,
                'unavailable_items' => $unavailableItems,
                'items_count' => array_sum(array_map(
                    fn (array $group): int => count($group['items']),
                    $stores
                )),
                'cart_items_count' => $cartItems->count(),
                'unavailable_items_count' => count($unavailableItems),
                'quantity_count' => $availableQuantityCount,
                'totals' => [
                    'subtotal' => $subtotal,
                    'discount' => $pricing === null
                        ? [
                            'amount' => '0.00',
                            'status' => 'not_configured',
                        ]
                        : [
                            'amount' => $this->centsToPrice($pricing['totals']['total_discount_minor']),
                            'status' => $pricing['totals']['total_discount_minor'] > 0 ? 'applied' : 'none',
                            'seller_funded_minor' => $pricing['totals']['seller_discount_minor']
                                + $pricing['totals']['store_voucher_minor']
                                + $pricing['totals']['seller_promotion_minor'],
                            'platform_funded_minor' => $pricing['totals']['platform_voucher_minor']
                                + $pricing['totals']['platform_promotion_minor'],
                            'voucher' => $pricing['voucher'],
                        ],
                    'tax' => $pricing === null
                        ? [
                            'amount' => null,
                            'status' => 'not_calculated',
                        ]
                        : [
                            'amount' => $pricing['totals']['tax_minor'] === null
                                ? null
                                : $this->centsToPrice($pricing['totals']['tax_minor']),
                            'status' => $pricing['totals']['tax_minor'] === null
                                ? 'not_configured'
                                : 'calculated',
                        ],
                    'shipping' => [
                        'amount' => $hasShippingSelection
                            ? $this->centsToPrice($selectedShippingCents)
                            : null,
                        'status' => $hasShippingSelection
                            ? 'selected'
                            : ($hasAvailableShipping ? 'awaiting_selection' : 'unavailable'),
                    ],
                    'customer_payable_amount' => $pricing !== null
                        && $pricing['totals']['tax_minor'] !== null
                        && $hasShippingSelection
                        ? $this->centsToPrice(
                            $pricing['totals']['buyer_subtotal_minor']
                            + $pricing['totals']['tax_minor']
                            + $selectedShippingCents
                        )
                        : null,
                    'grand_total' => null,
                    'is_final' => false,
                ],
                'payment_methods' => $paymentMethods,
                'can_proceed' => $availableQuantityCount > 0 && $hasAvailableShipping,
                'checkout_status' => $availableQuantityCount < 1
                    ? 'no_available_items'
                    : ($hasAvailableShipping ? 'preview_ready' : 'shipping_unavailable'),
            ];
        }, attempts: 3);
    }

    private function sumPricingItems(Collection $items): array
    {
        $totals = [
            'total_discount_minor' => 0,
            'seller_discount_minor' => 0,
            'store_voucher_minor' => 0,
            'seller_promotion_minor' => 0,
            'platform_voucher_minor' => 0,
            'platform_promotion_minor' => 0,
            'tax_minor' => 0,
        ];
        $taxConfigured = true;

        foreach ($items as $item) {
            $snapshot = $item['pricing_snapshot'];
            foreach (array_keys($totals) as $key) {
                if ($key === 'tax_minor') {
                    if ($snapshot[$key] === null) {
                        $taxConfigured = false;
                    } else {
                        $totals[$key] += $snapshot[$key];
                    }

                    continue;
                }

                $totals[$key] += $snapshot[$key];
            }
        }

        if (! $taxConfigured) {
            $totals['tax_minor'] = null;
        }

        return $totals;
    }

    private function voucherSnapshotForItems(Collection $items): ?array
    {
        $voucher = $items
            ->map(fn (array $item): ?array => $item['pricing_snapshot']['voucher'] ?? null)
            ->first(fn (?array $value): bool => $value !== null);
        if ($voucher === null) {
            return null;
        }

        $discount = $items->sum(
            fn (array $item): int => (int) ($item['pricing_snapshot']['voucher_discount_minor'] ?? 0)
        );

        return [
            ...$voucher,
            'discount_minor' => $discount,
            'seller_funded_minor' => $voucher['sponsor'] === 'seller' ? $discount : 0,
            'platform_funded_minor' => $voucher['sponsor'] === 'platform' ? $discount : 0,
        ];
    }

    private function resolveAddress(int $userId, ?int $addressId): Address
    {
        $addressQuery = Address::query()
            ->where('user_id', $userId)
            ->lockForUpdate();

        if ($addressId !== null) {
            $address = $addressQuery->whereKey($addressId)->first();
        } else {
            $address = $addressQuery
                ->where('is_default', true)
                ->orderBy('id')
                ->first();
        }

        if (! $address) {
            throw ValidationException::withMessages([
                'address_id' => $addressId !== null
                    ? 'The selected address is not available.'
                    : 'A default shipping address is required.',
            ]);
        }

        return $address;
    }

    private function validateCartItem(CartItem $cartItem): array
    {
        $product = Product::withTrashed()
            ->whereKey($cartItem->product_id)
            ->lockForUpdate()
            ->first();
        $variant = null;
        $store = null;
        $inventory = null;
        $reason = null;
        $quantity = (int) $cartItem->quantity;

        if ($quantity < 1) {
            $reason = 'The cart item quantity is invalid.';
        } elseif (! $product || $product->deleted_at !== null) {
            $reason = 'The product is no longer available.';
        } else {
            $store = Store::query()
                ->whereKey($product->store_id)
                ->lockForUpdate()
                ->first();

            if ($product->status !== 'active' || ! $store || $store->status !== 'active') {
                $reason = 'The product or store is inactive.';
            } elseif ($product->product_type === 'simple') {
                if ($cartItem->product_variant_id !== null) {
                    $reason = 'The selected variant is invalid for this product.';
                }
            } elseif ($product->product_type === 'variable') {
                if ($cartItem->product_variant_id === null) {
                    $reason = 'A valid product variant is required.';
                } else {
                    $variant = ProductVariant::query()
                        ->where('product_id', $product->id)
                        ->whereKey($cartItem->product_variant_id)
                        ->lockForUpdate()
                        ->first();

                    if (! $variant || ! $variant->is_active) {
                        $reason = 'The selected product variant is unavailable.';
                    }
                }
            } else {
                $reason = 'The product type is not available for checkout.';
            }
        }

        $price = $variant?->price ?? $product?->price;

        if ($reason === null) {
            $inventoryQuery = Inventory::query()
                ->where('store_id', $product->store_id)
                ->where('product_id', $product->id);

            if ($variant) {
                $inventoryQuery->where('product_variant_id', $variant->id);
            } else {
                $inventoryQuery->whereNull('product_variant_id');
            }

            $inventory = $inventoryQuery->lockForUpdate()->first();

            if (! $inventory) {
                $reason = 'Inventory is not configured for this item.';
            } elseif (
                $inventory->track_inventory &&
                $quantity > $inventory->available_quantity
            ) {
                $reason = 'The requested quantity exceeds available stock.';
            }
        }

        $result = [
            'cart_item_id' => $cartItem->id,
            'product' => $product ? [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'type' => $product->product_type,
            ] : null,
            'variant' => $variant ? [
                'id' => $variant->id,
                'sku' => $variant->sku,
            ] : null,
            'store' => $store ? [
                'id' => $store->id,
                'name' => $store->name,
            ] : null,
            'shipping_weight' => $variant?->weight ?? $product?->weight,
            'quantity' => $quantity,
            'unit_price' => $price,
            'available_quantity' => $inventory?->track_inventory
                ? $inventory->available_quantity
                : null,
            'stock_status' => ! $inventory
                ? 'unavailable'
                : ($inventory->track_inventory ? 'tracked' : 'not_tracked'),
            'is_available' => $reason === null,
            'unavailable_reason' => $reason,
            'subtotal' => $reason === null
                ? $this->centsToPrice($this->priceToCents($price) * $quantity)
                : '0.00',
        ];
        if ($reason === null) {
            $result['pricing_product'] = $product;
        }

        return $result;
    }

    private function presentAddress(Address $address): array
    {
        return [
            'id' => $address->id,
            'recipient_name' => $address->recipient_name,
            'phone' => $address->phone,
            'label' => $address->label,
            'country_code' => $address->country_code,
            'province' => $address->province,
            'city' => $address->city,
            'district' => $address->district,
            'village' => $address->village,
            'postal_code' => $address->postal_code,
            'address_detail' => $address->address_detail,
            'notes' => $address->notes,
        ];
    }

    private function priceToCents(?string $price): int
    {
        if ($price === null) {
            return 0;
        }

        [$whole, $fraction] = array_pad(explode('.', $price, 2), 2, '00');
        $fraction = str_pad(substr($fraction, 0, 2), 2, '0');

        return ((int) $whole * 100) + (int) $fraction;
    }

    private function centsToPrice(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
