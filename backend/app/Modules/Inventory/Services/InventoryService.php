<?php

namespace App\Modules\Inventory\Services;

use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    /**
     * Create inventory for a simple product.
     */
    public function createForProduct(
        Product $product,
        int $quantity = 0,
        int $lowStockThreshold = 5
    ): Inventory {
        return DB::transaction(function () use (
            $product,
            $quantity,
            $lowStockThreshold
        ) {
            $product = Product::query()
                ->lockForUpdate()
                ->findOrFail($product->id);

            if ($product->product_type !== 'simple') {
                throw ValidationException::withMessages([
                    'product' => 'Inventory without a variant is only allowed for simple products.',
                ]);
            }

            if ($quantity < 0 || $lowStockThreshold < 0) {
                throw ValidationException::withMessages([
                    'quantity' => 'Quantity and low stock threshold cannot be negative.',
                ]);
            }

            $exists = Inventory::query()
                ->where('product_id', $product->id)
                ->whereNull('product_variant_id')
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages([
                    'product' => 'Inventory for this product already exists.',
                ]);
            }

            return Inventory::create([
                'store_id' => $product->store_id,
                'product_id' => $product->id,
                'product_variant_id' => null,
                'quantity' => $quantity,
                'reserved_quantity' => 0,
                'low_stock_threshold' => $lowStockThreshold,
                'track_inventory' => true,
            ]);
        });
    }

    /**
     * Create inventory for a product variant.
     */
    public function createForVariant(
        ProductVariant $variant,
        int $quantity = 0,
        int $lowStockThreshold = 5
    ): Inventory {
        return DB::transaction(function () use (
            $variant,
            $quantity,
            $lowStockThreshold
        ) {
            $variant = ProductVariant::query()
                ->lockForUpdate()
                ->findOrFail($variant->id);

            $variant->load('product');

            if ($variant->product->product_type !== 'variable') {
                throw ValidationException::withMessages([
                    'variant' => 'Inventory variant requires a variable product.',
                ]);
            }

            if ($quantity < 0 || $lowStockThreshold < 0) {
                throw ValidationException::withMessages([
                    'quantity' => 'Quantity and low stock threshold cannot be negative.',
                ]);
            }

            $exists = Inventory::query()
                ->where('product_variant_id', $variant->id)
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages([
                    'variant' => 'Inventory for this variant already exists.',
                ]);
            }

            return Inventory::create([
                'store_id' => $variant->product->store_id,
                'product_id' => $variant->product_id,
                'product_variant_id' => $variant->id,
                'quantity' => $quantity,
                'reserved_quantity' => 0,
                'low_stock_threshold' => $lowStockThreshold,
                'track_inventory' => true,
            ]);
        });
    }

    /**
     * Add stock.
     */
    public function stockIn(
        int $inventoryId,
        int $quantity,
        ?string $notes = null,
        ?int $userId = null
    ): InventoryMovement {
        $this->validatePositiveQuantity($quantity);

        return $this->changeStock(
            $inventoryId,
            $quantity,
            'stock_in',
            $notes,
            $userId
        );
    }

    /**
     * Remove stock.
     */
    public function stockOut(
        int $inventoryId,
        int $quantity,
        ?string $notes = null,
        ?int $userId = null
    ): InventoryMovement {
        $this->validatePositiveQuantity($quantity);

        return $this->changeStock(
            $inventoryId,
            -$quantity,
            'stock_out',
            $notes,
            $userId
        );
    }

    public function adjustStock(
        int $inventoryId,
        int $newQuantity,
        ?string $notes = null,
        ?int $userId = null
    ): InventoryMovement {
        if ($newQuantity < 0) {
            throw ValidationException::withMessages([
                'quantity' => 'Stock quantity cannot be negative.',
            ]);
        }

        return DB::transaction(function () use (
            $inventoryId,
            $newQuantity,
            $notes,
            $userId
        ) {
            $inventory = Inventory::query()
                ->lockForUpdate()
                ->findOrFail($inventoryId);

            if (! $inventory->track_inventory) {
                throw ValidationException::withMessages([
                    'inventory' => 'Inventory tracking is disabled.',
                ]);
            }

            $difference = $newQuantity - $inventory->quantity;

            if ($newQuantity < $inventory->reserved_quantity) {
                throw ValidationException::withMessages([
                    'quantity' => 'Adjusted stock cannot be lower than reserved stock.',
                ]);
            }

            if ($difference === 0) {
                throw ValidationException::withMessages([
                    'quantity' => 'New stock quantity is the same as current stock.',
                ]);
            }

            $before = $inventory->quantity;
            $reserved = $inventory->reserved_quantity;

            $inventory->update([
                'quantity' => $newQuantity,
            ]);

            return $this->recordMovement(
                $inventory,
                'adjustment',
                abs($difference),
                $before,
                $newQuantity,
                $reserved,
                $reserved,
                $notes,
                $userId
            );
        });
    }

    /**
     * Reserve stock without changing physical quantity.
     */
    public function reserveStock(
        int $inventoryId,
        int $quantity,
        ?string $notes = null,
        ?int $userId = null,
        ?string $referenceType = null,
        ?int $referenceId = null
    ): InventoryMovement {
        return DB::transaction(function () use (
            $inventoryId,
            $quantity,
            $notes,
            $userId,
            $referenceType,
            $referenceId
        ) {
            $this->validatePositiveQuantity($quantity);

            $inventory = Inventory::query()
                ->lockForUpdate()
                ->findOrFail($inventoryId);

            $this->ensureInventoryTrackingEnabled($inventory);

            $available = $inventory->quantity
                - $inventory->reserved_quantity;

            if ($available < $quantity) {
                throw ValidationException::withMessages([
                    'quantity' => 'Insufficient available stock.',
                ]);
            }

            $quantityBefore = $inventory->quantity;
            $reservedBefore = $inventory->reserved_quantity;

            $inventory->update([
                'reserved_quantity' => $reservedBefore + $quantity,
            ]);

            return $this->recordMovement(
                $inventory,
                'reservation',
                $quantity,
                $quantityBefore,
                $quantityBefore,
                $reservedBefore,
                $inventory->reserved_quantity,
                $notes,
                $userId,
                $referenceType,
                $referenceId
            );
        });
    }

    /**
     * Release previously reserved stock.
     */
    public function releaseStock(
        int $inventoryId,
        int $quantity,
        ?string $notes = null,
        ?int $userId = null,
        ?string $referenceType = null,
        ?int $referenceId = null
    ): InventoryMovement {
        return DB::transaction(function () use (
            $inventoryId,
            $quantity,
            $notes,
            $userId,
            $referenceType,
            $referenceId
        ) {
            $this->validatePositiveQuantity($quantity);

            $inventory = Inventory::query()
                ->lockForUpdate()
                ->findOrFail($inventoryId);

            if ($inventory->reserved_quantity < $quantity) {
                throw ValidationException::withMessages([
                    'quantity' => 'Release quantity exceeds reserved stock.',
                ]);
            }

            $quantityBefore = $inventory->quantity;
            $reservedBefore = $inventory->reserved_quantity;

            $inventory->update([
                'reserved_quantity' => $reservedBefore - $quantity,
            ]);

            return $this->recordMovement(
                $inventory,
                'release',
                $quantity,
                $quantityBefore,
                $quantityBefore,
                $reservedBefore,
                $inventory->reserved_quantity,
                $notes,
                $userId,
                $referenceType,
                $referenceId
            );
        });
    }

    /**
     * Change physical stock with transaction and row locking.
     */
    private function changeStock(
        int $inventoryId,
        int $difference,
        string $type,
        ?string $notes,
        ?int $userId
    ): InventoryMovement {
        return DB::transaction(function () use (
            $inventoryId,
            $difference,
            $type,
            $notes,
            $userId
        ) {
            $this->validatePositiveQuantity(abs($difference));

            $inventory = Inventory::query()
                ->lockForUpdate()
                ->findOrFail($inventoryId);

            $this->ensureInventoryTrackingEnabled($inventory);

            $before = $inventory->quantity;
            $after = $before + $difference;

            if ($after < $inventory->reserved_quantity) {
                throw ValidationException::withMessages([
                    'quantity' => 'Insufficient available stock.',
                ]);
            }

            $reserved = $inventory->reserved_quantity;

            $inventory->update([
                'quantity' => $after,
            ]);

            return $this->recordMovement(
                $inventory,
                $type,
                abs($difference),
                $before,
                $after,
                $reserved,
                $reserved,
                $notes,
                $userId
            );
        });
    }

    /**
     * Record inventory movement.
     */
    private function recordMovement(
        Inventory $inventory,
        string $type,
        int $quantity,
        int $quantityBefore,
        int $quantityAfter,
        int $reservedBefore,
        int $reservedAfter,
        ?string $notes,
        ?int $userId,
        ?string $referenceType = null,
        ?int $referenceId = null
    ): InventoryMovement {
        return $inventory->movements()->create([
            'type' => $type,
            'quantity' => $quantity,
            'quantity_before' => $quantityBefore,
            'quantity_after' => $quantityAfter,
            'reserved_quantity_before' => $reservedBefore,
            'reserved_quantity_after' => $reservedAfter,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'notes' => $notes,
            'created_by' => $userId,
        ]);
    }

    /**
     * Ensure inventory tracking is enabled.
     */
    private function ensureInventoryTrackingEnabled(
        Inventory $inventory
    ): void {
        if (! $inventory->track_inventory) {
            throw ValidationException::withMessages([
                'inventory' => 'Inventory tracking is disabled.',
            ]);
        }
    }

    /**
     * Validate positive quantity.
     */
    private function validatePositiveQuantity(int $quantity): void
    {
        if ($quantity <= 0) {
            throw ValidationException::withMessages([
                'quantity' => 'Quantity must be greater than zero.',
            ]);
        }
    }

    /**
     * Get inventory movement history.
     */
    public function getMovements(
        int $inventoryId,
        int $perPage = 15
    ) {
        return InventoryMovement::query()
            ->where('inventory_id', $inventoryId)
            ->with('creator:id,name')
            ->latest()
            ->paginate($perPage);
    }

    /**
     * Validate product access.
     */
    public function validateProductAccess(
        Product $product,
        User $user
    ): void {
        $product->loadMissing('store');

        $store = $product->store;

        $isOwner = (int) $store->owner_id === (int) $user->id;

        $isManager = $store->members()
            ->where('user_id', $user->id)
            ->where('role', 'manager')
            ->where('status', 'active')
            ->exists();

        $isAdmin = $user->hasRole('super_admin') ||
            $user->hasRole('admin');

        if (! $isOwner && ! $isManager && ! $isAdmin) {
            abort(403, 'You do not have permission to manage this product.');
        }

        if (! $isAdmin && $store->status !== 'active') {
            throw ValidationException::withMessages([
                'product' => 'Products can only be managed in active stores.',
            ]);
        }
    }

    public function validateInventoryAccess(Inventory $inventory, User $user): void
    {
        $store = Store::findOrFail($inventory->store_id);

        $isOwner = $store->owner_id === $user->id;

        $isManager = $store->members()
            ->where('user_id', $user->id)
            ->where('role', 'manager')
            ->where('status', 'active')
            ->exists();

        $isAdmin = $user->hasRole('super_admin')
            || $user->hasRole('admin');

        if (! $isOwner && ! $isManager && ! $isAdmin) {
            abort(403, 'You do not have access to this inventory.');
        }

        if (! $isAdmin && $store->status !== 'active') {
            abort(403, 'This store is not active.');
        }
    }

    /**
     * Validate product variant access.
     */
    public function validateVariantAccess(
        ProductVariant $variant,
        User $user
    ): void {
        $variant->loadMissing('product.store');

        $this->validateProductAccess(
            $variant->product,
            $user
        );
    }
}
