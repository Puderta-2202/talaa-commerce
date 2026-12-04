<?php

namespace App\Modules\Checkout\Services;

use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Models\Address;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\OrderItem;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Shipping\Services\ShippingQuoteService;
use App\Modules\Voucher\Services\VoucherService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderCreationService
{
    private const MAX_ORDER_AMOUNT_MINOR = 999_999_999_999_999;

    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly PricingEngine $pricingEngine,
        private readonly ShippingQuoteService $shippingQuoteService,
        private readonly VoucherService $voucherService
    ) {}

    public function complete(
        int $userId,
        ?int $addressId,
        int $paymentMethodId,
        string $idempotencyKey,
        array $shippingMethodIds,
        ?string $voucherCode = null
    ): array {
        $shippingMethodIds = array_map('intval', $shippingMethodIds);
        ksort($shippingMethodIds);
        $voucherCode = $voucherCode === null ? null : strtoupper(trim($voucherCode));
        $requestHash = hash('sha256', json_encode([
            'address_id' => $addressId,
            'payment_method_id' => $paymentMethodId,
            'shipping_method_ids' => $shippingMethodIds,
            'voucher_code' => $voucherCode,
        ], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use (
            $userId,
            $addressId,
            $paymentMethodId,
            $idempotencyKey,
            $requestHash,
            $shippingMethodIds,
            $voucherCode
        ): array {
            $user = User::query()
                ->whereKey($userId)
                ->lockForUpdate()
                ->firstOrFail();

            $existingGroup = OrderGroup::query()
                ->where('user_id', $userId)
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existingGroup) {
                if (! hash_equals((string) $existingGroup->request_hash, $requestHash)) {
                    abort(409, 'This idempotency key was already used with a different request.');
                }

                return [
                    'order_group' => $this->loadOrderGroup($existingGroup),
                    'replayed' => true,
                ];
            }

            // Keep a consistent lock order: user, cart/items, address, products,
            // stores, variants, inventory rows by ID, payment, shipping method/zone/rates,
            // then voucher and pricing policy rows.
            $cart = Cart::query()
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            if (! $cart) {
                $this->throwCartUnavailable();
            }

            $cartItems = $cart->items()
                ->orderBy('product_id')
                ->orderBy('product_variant_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($cartItems->isEmpty()) {
                $this->throwCartUnavailable();
            }

            $address = $this->resolveAddress($userId, $addressId);
            $products = $this->lockProducts($cartItems);
            $stores = $this->lockStores($products);
            $variants = $this->lockVariants($cartItems);
            $inventories = $this->lockInventories($cartItems);

            $validatedItems = $this->validateItems(
                $cartItems,
                $products,
                $stores,
                $variants,
                $inventories
            );

            $paymentMethod = PaymentMethod::query()
                ->whereKey($paymentMethodId)
                ->lockForUpdate()
                ->first();

            if (! $paymentMethod || ! $paymentMethod->is_active) {
                throw ValidationException::withMessages([
                    'payment_method_id' => 'The selected payment method is not active.',
                ]);
            }

            $shippingInputs = $validatedItems
                ->groupBy('store_id')
                ->map(fn (Collection $items, int|string $storeId): array => [
                    'store_id' => (int) $storeId,
                    'items' => $items->map(fn (array $item): array => [
                        'quantity' => $item['quantity'],
                        'weight' => $item['variant']?->weight ?? $item['product']->weight,
                    ])->all(),
                ])
                ->values()
                ->all();
            $shippingQuotes = $this->shippingQuoteService->validateSelections(
                $address,
                $shippingInputs,
                $shippingMethodIds
            );
            $shippingTotalMinor = $this->shippingQuoteService->sumQuoteAmounts($shippingQuotes);

            $addressSnapshot = $this->addressSnapshot($address);
            $voucher = $this->voucherService->prepareForCheckout(
                $voucherCode,
                $userId,
                $validatedItems,
                true
            );
            $pricing = $this->pricingEngine->priceItems($validatedItems, $voucher);
            $validatedItems = $pricing['items'];
            $pricingTotals = $pricing['totals'];
            $subtotalCents = $pricingTotals['gross_subtotal_minor'];
            $subtotal = $this->centsToPrice($subtotalCents);
            $discountCents = $pricingTotals['total_discount_minor'];
            $discountAmount = $this->centsToPrice($discountCents);
            $sellerSettlement = $this->centsToPrice(
                $pricingTotals['seller_settlement_minor']
            );
            $groupPricingSnapshot = $this->orderPricingSnapshot(
                $pricing,
                $pricingTotals,
                null,
                $pricing['checkout_fixed_fee']
            );
            $groupPricingSnapshot['voucher'] = $pricing['voucher'];
            $taxConfigured = $pricingTotals['tax_minor'] !== null;
            $groupGrandTotalMinor = $taxConfigured
                ? $this->checkedMinorSum([
                    $pricingTotals['buyer_subtotal_minor'],
                    $pricingTotals['tax_minor'],
                    $shippingTotalMinor,
                ])
                : null;
            $groupPricingSnapshot['shipping'] = [
                'status' => 'quoted',
                'buyer_amount_minor' => $shippingTotalMinor,
                'actual_cost_minor' => null,
                'subsidy_minor' => null,
                'orders' => collect($shippingQuotes)->mapWithKeys(
                    fn (array $quote, int $storeId): array => [
                        $storeId => $this->shippingSnapshot($quote),
                    ]
                )->all(),
            ];
            $groupPricingSnapshot['buyer']['shipping_minor'] = $shippingTotalMinor;
            $groupPricingSnapshot['buyer']['payable_before_shipping_minor'] = $this->checkedMinorSum([
                $groupPricingSnapshot['buyer']['payable_before_shipping_minor'],
                $shippingTotalMinor,
            ]);
            $groupPricingSnapshot['buyer']['grand_total_minor'] = $groupGrandTotalMinor;
            $groupPricingSnapshot['buyer']['grand_total_status'] = $taxConfigured
                ? 'finalized'
                : 'tax_not_configured';

            $orderGroup = OrderGroup::create([
                'user_id' => $userId,
                'order_group_number' => 'GRP-'.Str::upper(str_replace('-', '', (string) Str::uuid())),
                'subtotal' => $subtotal,
                'discount_amount' => $discountAmount,
                'shipping_amount' => $this->centsToPrice($shippingTotalMinor),
                'tax_amount' => $pricingTotals['tax_minor'] === null
                    ? null
                    : $this->centsToPrice($pricingTotals['tax_minor']),
                'grand_total' => $groupGrandTotalMinor === null
                    ? null
                    : $this->centsToPrice($groupGrandTotalMinor),
                'seller_settlement_amount' => $sellerSettlement,
                'pricing_snapshot' => $groupPricingSnapshot,
                'payment_status' => OrderPaymentStatus::UNPAID,
                'status' => OrderStatus::PENDING,
                'payment_method' => $paymentMethod->code,
                'billing_address' => null,
                'shipping_address' => $addressSnapshot,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
                'pricing_status' => $taxConfigured ? 'finalized' : 'awaiting_tax_configuration',
            ]);

            if ($pricing['voucher'] !== null) {
                $this->voucherService->recordRedemption(
                    $pricing['voucher'],
                    $userId,
                    (int) $orderGroup->id
                );
            }

            $groupedItems = $validatedItems->groupBy('store_id');
            $ordersByStore = collect();

            foreach ($groupedItems as $storeId => $items) {
                $store = $stores->get((int) $storeId);
                $orderTotals = $this->sumPricingItems($items);
                $orderFixedFee = $pricing['orders'][(int) $storeId];
                $shippingQuote = $shippingQuotes[(int) $storeId];
                $orderShippingMinor = $shippingQuote['amount_minor'];
                $orderTotals['fixed_fee_minor'] = $orderFixedFee['fixed_fee_minor'];
                $orderTotals['seller_settlement_minor'] = $orderFixedFee['seller_settlement_minor'];
                $orderSubtotal = $this->centsToPrice($orderTotals['gross_subtotal_minor']);
                $orderDiscount = $this->centsToPrice(
                    $orderTotals['total_discount_minor']
                );
                $orderPricing = $this->orderPricingSnapshot(
                    [
                        'policies' => $pricing['policies'],
                        'voucher' => $this->voucherSnapshotForItems($items),
                    ],
                    $orderTotals,
                    $orderFixedFee
                );
                $orderGrandTotalMinor = $orderTotals['tax_minor'] === null
                    ? null
                    : $this->checkedMinorSum([
                        $orderTotals['buyer_subtotal_minor'],
                        $orderTotals['tax_minor'],
                        $orderShippingMinor,
                    ]);
                $orderPricing['shipping'] = $this->shippingSnapshot($shippingQuote);
                $orderPricing['buyer']['shipping_minor'] = $orderShippingMinor;
                $orderPricing['buyer']['payable_before_shipping_minor'] = $this->checkedMinorSum([
                    $orderPricing['buyer']['payable_before_shipping_minor'],
                    $orderShippingMinor,
                ]);
                $orderPricing['buyer']['grand_total_minor'] = $orderGrandTotalMinor;
                $orderPricing['buyer']['grand_total_status'] = $orderGrandTotalMinor === null
                    ? 'tax_not_configured'
                    : 'finalized';
                $order = $orderGroup->orders()->create([
                    'store_id' => $store->id,
                    'store_name' => $store->name,
                    'order_number' => 'ORD-'.Str::upper(str_replace('-', '', (string) Str::uuid())),
                    'status' => OrderStatus::PENDING,
                    'subtotal' => $orderSubtotal,
                    'discount_amount' => $orderDiscount,
                    'shipping_amount' => $this->centsToPrice($orderShippingMinor),
                    'shipping_method' => $shippingQuote['shipping_method_name'],
                    'tax_amount' => $orderTotals['tax_minor'] === null
                        ? null
                        : $this->centsToPrice($orderTotals['tax_minor']),
                    'grand_total' => $orderGrandTotalMinor === null
                        ? null
                        : $this->centsToPrice($orderGrandTotalMinor),
                    'seller_settlement_amount' => $this->centsToPrice(
                        $orderFixedFee['seller_settlement_minor']
                    ),
                    'pricing_snapshot' => $orderPricing,
                    'shipping_address' => $addressSnapshot,
                    'payment_status' => OrderPaymentStatus::UNPAID,
                    'payment_method' => $paymentMethod->code,
                    'pricing_status' => $orderGrandTotalMinor === null
                        ? 'awaiting_tax_configuration'
                        : 'finalized',
                ]);

                $ordersByStore->put((int) $storeId, $order);
            }

            foreach ($validatedItems as $item) {
                if ($item['inventory']->track_inventory) {
                    $order = $ordersByStore->get($item['store_id']);
                    $this->inventoryService->reserveStock(
                        $item['inventory']->id,
                        $item['quantity'],
                        'Order reservation '.$order->order_number,
                        $userId,
                        'order',
                        $order->id
                    );
                }
            }

            foreach ($groupedItems as $storeId => $items) {
                $order = $ordersByStore->get((int) $storeId);

                foreach ($items as $item) {
                    $this->createOrderItem($order, $item);
                }
            }

            $cart->items()->delete();

            return [
                'order_group' => $this->loadOrderGroup($orderGroup),
                'replayed' => false,
            ];
        }, attempts: 3);
    }

    private function resolveAddress(int $userId, ?int $addressId): Address
    {
        $query = Address::query()
            ->where('user_id', $userId)
            ->lockForUpdate();

        $address = $addressId !== null
            ? $query->whereKey($addressId)->first()
            : $query->where('is_default', true)->orderBy('id')->first();

        if (! $address) {
            throw ValidationException::withMessages([
                'address_id' => $addressId !== null
                    ? 'The selected address is not available.'
                    : 'A default shipping address is required.',
            ]);
        }

        return $address;
    }

    private function lockProducts(Collection $cartItems): Collection
    {
        return Product::withTrashed()
            ->whereIn('id', $cartItems->pluck('product_id')->unique())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    private function lockStores(Collection $products): Collection
    {
        return Store::query()
            ->whereIn('id', $products->pluck('store_id')->unique())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    private function lockVariants(Collection $cartItems): Collection
    {
        return ProductVariant::query()
            ->whereIn(
                'id',
                $cartItems->pluck('product_variant_id')->filter()->unique()
            )
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    private function lockInventories(Collection $cartItems): Collection
    {
        $pairs = $cartItems
            ->map(fn (CartItem $item): array => [
                'product_id' => (int) $item->product_id,
                'variant_id' => $item->product_variant_id === null
                    ? null
                    : (int) $item->product_variant_id,
            ])
            ->unique(fn (array $pair): string => $this->inventoryKey(
                $pair['product_id'],
                $pair['variant_id']
            ))
            ->values();

        $query = Inventory::query()->where(function ($inventoryQuery) use ($pairs): void {
            foreach ($pairs as $pair) {
                $inventoryQuery->orWhere(function ($pairQuery) use ($pair): void {
                    $pairQuery->where('product_id', $pair['product_id']);

                    if ($pair['variant_id'] === null) {
                        $pairQuery->whereNull('product_variant_id');
                    } else {
                        $pairQuery->where('product_variant_id', $pair['variant_id']);
                    }
                });
            }
        });

        return $query
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (Inventory $inventory): string => $this->inventoryKey(
                (int) $inventory->product_id,
                $inventory->product_variant_id === null
                    ? null
                    : (int) $inventory->product_variant_id
            ));
    }

    private function validateItems(
        Collection $cartItems,
        Collection $products,
        Collection $stores,
        Collection $variants,
        Collection $inventories
    ): Collection {
        $validated = collect();
        $subtotalCents = 0;

        foreach ($cartItems as $cartItem) {
            $product = $products->get((int) $cartItem->product_id);
            $variantId = $cartItem->product_variant_id === null
                ? null
                : (int) $cartItem->product_variant_id;
            $variant = $variantId === null ? null : $variants->get($variantId);
            $store = $product ? $stores->get((int) $product->store_id) : null;
            $quantity = (int) $cartItem->quantity;

            if ($quantity < 1) {
                $this->throwInvalidItem($cartItem, 'Quantity must be greater than zero.');
            }

            if (! $product || $product->deleted_at !== null || $product->status !== 'active') {
                $this->throwInvalidItem($cartItem, 'The product is no longer available.');
            }

            if (! $store || $store->status !== 'active') {
                $this->throwInvalidItem($cartItem, 'The product store is no longer active.');
            }

            if ($product->product_type === 'simple') {
                if ($variantId !== null) {
                    $this->throwInvalidItem($cartItem, 'A variant cannot be used with a simple product.');
                }
            } elseif ($product->product_type === 'variable') {
                if (! $variant || (int) $variant->product_id !== (int) $product->id || ! $variant->is_active) {
                    $this->throwInvalidItem($cartItem, 'The selected product variant is unavailable.');
                }
            } else {
                $this->throwInvalidItem($cartItem, 'This product type cannot be ordered.');
            }

            $inventory = $inventories->get($this->inventoryKey(
                (int) $product->id,
                $variantId
            ));

            if (! $inventory) {
                $this->throwInvalidItem($cartItem, 'Inventory is not configured for this item.');
            }

            if ((int) $inventory->store_id !== (int) $store->id) {
                $this->throwInvalidItem($cartItem, 'Inventory is not configured for this product store.');
            }

            if (
                $inventory->track_inventory &&
                $quantity > $inventory->available_quantity
            ) {
                $this->throwInvalidItem($cartItem, 'The requested quantity exceeds available stock.');
            }

            $unitPrice = $variant?->price ?? $product->price;
            $unitPriceCents = $this->priceToCents((string) $unitPrice);
            if ($unitPriceCents < 0 || $unitPriceCents > intdiv(PHP_INT_MAX, $quantity)) {
                $this->throwInvalidItem($cartItem, 'The item price exceeds the supported order amount.');
            }

            $lineSubtotalCents = $unitPriceCents * $quantity;
            if ($subtotalCents > PHP_INT_MAX - $lineSubtotalCents) {
                $this->throwInvalidItem($cartItem, 'The cart subtotal exceeds the supported order amount.');
            }

            $subtotalCents += $lineSubtotalCents;
            $validated->push([
                'cart_item_id' => $cartItem->id,
                'product' => $product,
                'variant' => $variant,
                'store_id' => (int) $store->id,
                'inventory' => $inventory,
                'quantity' => $quantity,
                'unit_price' => (string) $unitPrice,
                'unit_price_cents' => $unitPriceCents,
                'subtotal_cents' => $lineSubtotalCents,
            ]);
        }

        return $validated;
    }

    private function createOrderItem(Order $order, array $item): OrderItem
    {
        /** @var Product $product */
        $product = $item['product'];
        /** @var ProductVariant|null $variant */
        $variant = $item['variant'];
        $variantAttributes = [];
        $variantName = null;

        if ($variant) {
            $variant->loadMissing('optionValues.option');
            foreach ($variant->optionValues as $optionValue) {
                $variantAttributes[$optionValue->option?->name ?? 'option'] = $optionValue->value;
            }
            $variantName = implode(' / ', array_values($variantAttributes));
        }

        $product->loadMissing('primaryImage');
        $unitWeight = $variant?->weight ?? $product->weight;
        $totalWeight = $unitWeight === null
            ? null
            : number_format((float) $unitWeight * $item['quantity'], 3, '.', '');
        $subtotal = $this->centsToPrice($item['subtotal_cents']);

        return $order->items()->create([
            'product_id' => $product->id,
            'product_variant_id' => $variant?->id,
            'product_name' => $product->name,
            'product_sku' => $product->sku,
            'variant_name' => $variantName,
            'variant_sku' => $variant?->sku,
            'variant_attributes' => $variantAttributes === [] ? null : $variantAttributes,
            'product_image' => $product->primaryImage?->image_path,
            'unit_price' => $item['unit_price'],
            'quantity' => $item['quantity'],
            'discount_amount' => $item['discount_amount'],
            'tax_amount' => $item['tax_amount'],
            'subtotal' => $subtotal,
            'total' => $item['total'],
            'unit_weight' => $unitWeight,
            'total_weight' => $totalWeight,
            'pricing_snapshot' => $item['pricing_snapshot'],
        ]);
    }

    private function sumPricingItems(Collection $items): array
    {
        $totals = [
            'gross_subtotal_minor' => 0,
            'seller_discount_minor' => 0,
            'store_voucher_minor' => 0,
            'platform_voucher_minor' => 0,
            'seller_promotion_minor' => 0,
            'platform_promotion_minor' => 0,
            'total_discount_minor' => 0,
            'buyer_product_amount_minor' => 0,
            'buyer_service_fee_minor' => 0,
            'buyer_fixed_fee_minor' => 0,
            'buyer_subtotal_minor' => 0,
            'commission_minor' => 0,
            'service_fee_minor' => 0,
            'fixed_fee_minor' => 0,
            'seller_settlement_minor' => 0,
            'tax_minor' => 0,
            'tax_configured' => true,
        ];

        foreach ($items as $item) {
            foreach (array_keys($totals) as $key) {
                if ($key === 'tax_configured') {
                    if ($item['pricing_snapshot']['tax_minor'] === null) {
                        $totals[$key] = false;
                    }

                    continue;
                }

                if ($key === 'tax_minor') {
                    if ($item['pricing_snapshot']['tax_minor'] !== null) {
                        $totals[$key] += $item['pricing_snapshot']['tax_minor'];
                    }

                    continue;
                }

                $totals[$key] += $item['pricing_snapshot'][$key];
            }
        }

        if (! $totals['tax_configured']) {
            $totals['tax_minor'] = null;
        }

        return $totals;
    }

    private function orderPricingSnapshot(
        array $pricing,
        array $totals,
        ?array $orderFixedFee = null,
        ?array $checkoutFixedFee = null
    ): array {
        $buyerProductAmount = $totals['buyer_product_amount_minor'];
        $payableBeforeShipping = $totals['buyer_subtotal_minor']
            + ($totals['tax_minor'] ?? 0);
        $sellerFixedFee = $orderFixedFee ?? ($pricing['group_fixed_fee'] ?? []);

        return [
            'currency' => 'IDR',
            'arithmetic_unit' => 'one_hundredth_idr',
            'shipping' => [
                'status' => 'draft',
                'amount_minor' => null,
            ],
            'buyer' => [
                'gross_subtotal_minor' => $totals['gross_subtotal_minor'],
                'seller_discount_minor' => $totals['seller_discount_minor'],
                'store_voucher_minor' => $totals['store_voucher_minor'],
                'platform_voucher_minor' => $totals['platform_voucher_minor'],
                'seller_promotion_minor' => $totals['seller_promotion_minor'],
                'platform_promotion_minor' => $totals['platform_promotion_minor'],
                'total_discount_minor' => $totals['total_discount_minor'],
                'product_subtotal_minor' => $buyerProductAmount,
                'service_fee_minor' => $totals['buyer_service_fee_minor'],
                'fixed_fee_minor' => $totals['buyer_fixed_fee_minor'],
                'subtotal_before_tax_minor' => $totals['buyer_subtotal_minor'],
                'tax_minor' => $totals['tax_minor'],
                'tax_status' => $totals['tax_configured'] ? 'calculated' : 'not_configured',
                'payable_before_shipping_minor' => $payableBeforeShipping,
                'grand_total_minor' => null,
                'grand_total_status' => 'draft_shipping',
            ],
            'seller' => [
                'seller_funded_discount_minor' => $totals['seller_discount_minor']
                    + $totals['store_voucher_minor']
                    + $totals['seller_promotion_minor'],
                'commission_minor' => $totals['commission_minor'],
                'service_fee_minor' => $totals['service_fee_minor'],
                'fixed_fee_minor' => $totals['fixed_fee_minor'],
                'fixed_fee_basis' => $sellerFixedFee['basis'] ?? null,
                'fixed_fee_policy_sources' => $sellerFixedFee['policy_sources'] ?? [],
                'settlement_minor' => $totals['seller_settlement_minor'],
                'settlement_status' => 'estimated_pending_order_completion',
            ],
            'platform' => $checkoutFixedFee === null
                ? null
                : [
                    'fixed_fee_minor' => $checkoutFixedFee['amount_minor'],
                    'fixed_fee_basis' => $checkoutFixedFee['basis'],
                    'fixed_fee_policy_source' => $checkoutFixedFee['policy_source'],
                    'allocation' => 'platform_absorbed',
                    'seller_deduction_minor' => 0,
                ],
            'voucher' => $pricing['voucher'] ?? null,
            'policies' => $pricing['policies'] ?? [],
        ];
    }

    private function voucherSnapshotForItems(Collection $items): ?array
    {
        $itemVoucher = $items
            ->map(fn (array $item): ?array => $item['pricing_snapshot']['voucher'] ?? null)
            ->first(fn (?array $voucher): bool => $voucher !== null);
        if ($itemVoucher === null) {
            return null;
        }

        $discountMinor = $items->sum(
            fn (array $item): int => (int) ($item['pricing_snapshot']['voucher_discount_minor'] ?? 0)
        );

        return [
            ...$itemVoucher,
            'discount_minor' => $discountMinor,
            'seller_funded_minor' => $itemVoucher['sponsor'] === 'seller' ? $discountMinor : 0,
            'platform_funded_minor' => $itemVoucher['sponsor'] === 'platform' ? $discountMinor : 0,
        ];
    }

    private function shippingSnapshot(array $quote): array
    {
        return [
            'status' => 'quoted',
            'shipping_method_id' => $quote['shipping_method_id'],
            'method_name' => $quote['shipping_method_name'],
            'rate_id' => $quote['rate_id'],
            'zone_id' => $quote['zone_id'],
            'calculation_type' => $quote['calculation_type'],
            'estimate_min_days' => $quote['estimate_min_days'],
            'estimate_max_days' => $quote['estimate_max_days'],
            'buyer_amount_minor' => $quote['amount_minor'],
            'actual_cost_minor' => null,
            'subsidy_minor' => null,
        ];
    }

    private function addressSnapshot(Address $address): array
    {
        return [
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

    private function loadOrderGroup(OrderGroup $orderGroup): OrderGroup
    {
        return $orderGroup->fresh([
            'orders' => fn ($query) => $query->orderBy('id'),
            'orders.items' => fn ($query) => $query->orderBy('id'),
        ]);
    }

    private function inventoryKey(int $productId, ?int $variantId): string
    {
        return $productId.':'.($variantId ?? 'simple');
    }

    private function throwCartUnavailable(): never
    {
        throw ValidationException::withMessages([
            'cart' => 'Your cart is empty or unavailable.',
        ]);
    }

    private function throwInvalidItem(CartItem $cartItem, string $message): never
    {
        throw ValidationException::withMessages([
            'cart_items.'.$cartItem->id => $message,
        ]);
    }

    private function priceToCents(string $price): int
    {
        [$whole, $fraction] = array_pad(explode('.', $price, 2), 2, '00');
        $fraction = str_pad(substr($fraction, 0, 2), 2, '0');

        return ((int) $whole * 100) + (int) $fraction;
    }

    private function centsToPrice(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<int, int>  $amounts
     */
    private function checkedMinorSum(array $amounts): int
    {
        $total = 0;

        foreach ($amounts as $amount) {
            if ($amount < 0 || $amount > self::MAX_ORDER_AMOUNT_MINOR - $total) {
                throw ValidationException::withMessages([
                    'shipping' => 'The finalized order total exceeds the supported amount.',
                ]);
            }

            $total += $amount;
        }

        return $total;
    }

    private function sumSubtotals(Collection $items): int
    {
        return $items->reduce(
            fn (int $subtotal, array $item): int => $subtotal + $item['subtotal_cents'],
            0
        );
    }
}
