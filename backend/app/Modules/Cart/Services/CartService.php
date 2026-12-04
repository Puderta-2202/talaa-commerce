<?php

namespace App\Modules\Cart\Services;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CartService
{
    public function getCart(int $userId): array
    {
        $cart = $this->cartForUser($userId);

        return $this->presentCart($cart);
    }

    public function addItem(
        int $userId,
        int $productId,
        ?int $variantId,
        int $quantity
    ): array {
        $cart = $this->cartForUser($userId);

        DB::transaction(function () use ($cart, $productId, $variantId, $quantity): void {
            $lockedCart = Cart::query()
                ->whereKey($cart->id)
                ->lockForUpdate()
                ->firstOrFail();

            $existingItem = $lockedCart->items()
                ->where('product_id', $productId)
                ->when(
                    $variantId === null,
                    fn ($query) => $query->whereNull('product_variant_id'),
                    fn ($query) => $query->where('product_variant_id', $variantId)
                )
                ->lockForUpdate()
                ->first();

            $newQuantity = $quantity + ($existingItem?->quantity ?? 0);
            $this->validateSellableItem($productId, $variantId, $newQuantity);

            if ($existingItem) {
                $existingItem->update(['quantity' => $newQuantity]);

                return;
            }

            $lockedCart->items()->create([
                'product_id' => $productId,
                'product_variant_id' => $variantId,
                'quantity' => $quantity,
            ]);
        });

        return $this->presentCart($cart->fresh());
    }

    public function updateItem(int $userId, int $itemId, int $quantity): array
    {
        DB::transaction(function () use ($userId, $itemId, $quantity): void {
            $cart = $this->lockedOwnedCart($userId);
            $item = $cart->items()->whereKey($itemId)->lockForUpdate()->firstOrFail();

            $this->validateSellableItem(
                (int) $item->product_id,
                $item->product_variant_id === null ? null : (int) $item->product_variant_id,
                $quantity
            );

            $item->update(['quantity' => $quantity]);
        });

        return $this->presentCart($this->cartForUser($userId));
    }

    public function removeItem(int $userId, int $itemId): array
    {
        DB::transaction(function () use ($userId, $itemId): void {
            $cart = $this->lockedOwnedCart($userId);
            $cart->items()->whereKey($itemId)->lockForUpdate()->firstOrFail()->delete();
        });

        return $this->getCart($userId);
    }

    public function clearCart(int $userId): array
    {
        $cart = $this->cartForUser($userId);

        DB::transaction(function () use ($cart): void {
            Cart::query()
                ->whereKey($cart->id)
                ->lockForUpdate()
                ->firstOrFail()
                ->items()
                ->delete();
        });

        return $this->presentCart($cart->fresh());
    }

    private function cartForUser(int $userId): Cart
    {
        return Cart::query()->firstOrCreate(['user_id' => $userId]);
    }

    private function lockedOwnedCart(int $userId): Cart
    {
        return Cart::query()
            ->where('user_id', $userId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function validateSellableItem(
        int $productId,
        ?int $variantId,
        int $quantity
    ): void {
        $product = Product::query()
            ->with('store')
            ->lockForUpdate()
            ->find($productId);

        if (! $product || $product->status !== 'active' || $product->store?->status !== 'active') {
            $this->throwUnavailableProduct();
        }

        $variant = null;

        if ($product->product_type === 'simple') {
            if ($variantId !== null) {
                $this->throwUnavailableProduct('The selected variant does not belong to a simple product.');
            }
        } elseif ($product->product_type === 'variable') {
            if ($variantId === null) {
                $this->throwUnavailableProduct('A variant must be selected for this product.');
            }

            $variant = ProductVariant::query()
                ->where('product_id', $product->id)
                ->whereKey($variantId)
                ->lockForUpdate()
                ->first();

            if (! $variant || ! $variant->is_active) {
                $this->throwUnavailableProduct('The selected variant is not available.');
            }
        } else {
            $this->throwUnavailableProduct();
        }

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
            throw ValidationException::withMessages([
                'product_id' => 'Inventory is not configured for this item.',
            ]);
        }

        if (
            $inventory->track_inventory &&
            $quantity > $inventory->available_quantity
        ) {
            throw ValidationException::withMessages([
                'quantity' => 'The requested quantity exceeds available stock.',
            ]);
        }
    }

    private function throwUnavailableProduct(
        string $message = 'This product is no longer available.'
    ): never {
        throw ValidationException::withMessages([
            'product_id' => $message,
        ]);
    }

    private function presentCart(Cart $cart): array
    {
        $cart->load([
            'items.product.store',
            'items.variant',
            'items.product.inventories',
            'items.variant.inventory',
        ]);

        $stores = [];
        $cartSubtotalCents = 0;

        foreach ($cart->items as $item) {
            $line = $this->presentItem($item);
            $storeId = $line['store']['id'] ?? 'unavailable';
            $storeKey = (string) $storeId;

            if (! isset($stores[$storeKey])) {
                $stores[$storeKey] = [
                    'store' => $line['store'],
                    'items' => [],
                    'subtotal' => '0.00',
                    '_subtotal_cents' => 0,
                ];
            }

            $stores[$storeKey]['items'][] = $line;

            if ($line['is_available']) {
                $lineCents = $this->priceToCents($line['unit_price']) * $item->quantity;
                $stores[$storeKey]['_subtotal_cents'] += $lineCents;
                $cartSubtotalCents += $lineCents;
            }
        }

        foreach ($stores as &$store) {
            $store['subtotal'] = $this->centsToPrice($store['_subtotal_cents']);
            unset($store['_subtotal_cents']);
        }
        unset($store);

        return [
            'id' => $cart->id,
            'stores' => array_values($stores),
            'items_count' => $cart->items->count(),
            'quantity_count' => $cart->items->sum('quantity'),
            'subtotal' => $this->centsToPrice($cartSubtotalCents),
            'total' => $this->centsToPrice($cartSubtotalCents),
        ];
    }

    private function presentItem(CartItem $item): array
    {
        $product = $item->product;
        $variant = $item->variant;
        $store = $product?->store;
        $inventory = $variant
            ? $variant->inventory
            : $product?->inventories->firstWhere('product_variant_id', null);
        $unavailableReason = null;

        if (! $product || $product->deleted_at !== null) {
            $unavailableReason = 'Product is no longer available.';
        } elseif ($product->status !== 'active' || $store?->status !== 'active') {
            $unavailableReason = 'Product or store is inactive.';
        } elseif (
            ($product->product_type === 'simple' && $variant !== null) ||
            ($product->product_type === 'variable' && $variant === null) ||
            ($variant && ((int) $variant->product_id !== (int) $product->id || ! $variant->is_active))
        ) {
            $unavailableReason = 'The selected product variant is unavailable.';
        } elseif (! $inventory) {
            $unavailableReason = 'Inventory is not configured for this item.';
        } elseif (
            $inventory->track_inventory &&
            $inventory->available_quantity < $item->quantity
        ) {
            $unavailableReason = 'The requested quantity exceeds available stock.';
        }

        $unitPrice = $variant?->price ?? $product?->price;
        $isAvailable = $unavailableReason === null;

        return [
            'id' => $item->id,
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
            'quantity' => $item->quantity,
            'unit_price' => $unitPrice,
            'available_quantity' => $inventory?->track_inventory
                ? $inventory->available_quantity
                : null,
            'is_available' => $isAvailable,
            'unavailable_reason' => $unavailableReason,
            'subtotal' => $isAvailable
                ? $this->centsToPrice($this->priceToCents($unitPrice) * $item->quantity)
                : '0.00',
        ];
    }

    private function priceToCents(?string $price): int
    {
        if ($price === null) {
            return 0;
        }

        [$whole, $fraction] = array_pad(explode('.', number_format((float) $price, 2, '.', '')), 2, '00');

        return ((int) $whole * 100) + (int) $fraction;
    }

    private function centsToPrice(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
