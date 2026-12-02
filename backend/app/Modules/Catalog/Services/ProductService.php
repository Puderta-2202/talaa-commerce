<?php

namespace App\Modules\Catalog\Services;

use App\Models\Product;
use App\Models\Store;
use App\Models\Category;
use App\Models\Brand;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProductService
{
    /**
     * Create a new product.
     */
    public function create(array $data, User $user): Product
    {
        return DB::transaction(function () use ($data, $user) {
            $store = Store::query()
                ->whereKey($data['store_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $this->validateStoreOwnership($store, $user);

            $this->validateReferences($data);

            $data['created_by'] = $user->id;
            $data['slug'] = $this->generateUniqueSlug(
                $store->id,
                $data['name']
            );

            return Product::create($data);
        });
    }

    /**
     * Update an existing product.
     */
    public function update(
        Product $product,
        array $data,
        User $user
    ): Product {
        return DB::transaction(function () use ($product, $data, $user) {
            $product = Product::query()
                ->whereKey($product->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->validateStoreOwnership($product->store, $user);

            $this->validateReferences($data);

            if (
                isset($data['name']) &&
                $data['name'] !== $product->name
            ) {
                $data['slug'] = $this->generateUniqueSlug(
                    $product->store_id,
                    $data['name'],
                    $product->id
                );
            }

            unset($data['store_id'], $data['created_by']);

            $product->update($data);

            return $product->fresh([
                'store',
                'category',
                'brand',
                'creator',
            ]);
        });
    }

    /**
     * Delete a product using soft delete.
     */
    public function delete(Product $product, User $user): void
    {
        DB::transaction(function () use ($product, $user) {
            $product = Product::query()
                ->whereKey($product->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->validateStoreOwnership($product->store, $user);

            $product->delete();
        });
    }

    /**
     * Validate store ownership.
     */
    private function validateStoreOwnership(
        Store $store,
        User $user
    ): void {
        $isOwner = (int) $store->owner_id === (int) $user->id;

        $isManager = $store->members()
            ->where('user_id', $user->id)
            ->where('role', 'manager')
            ->where('status', 'active')
            ->exists();

        if (
            ! $isOwner &&
            ! $isManager &&
            ! $user->hasRole('super_admin') &&
            ! $user->hasRole('admin')
        ) {
            throw ValidationException::withMessages([
                'store_id' => 'You do not have permission to manage this store.',
            ]);
        }

        if ($store->status !== 'active') {
            throw ValidationException::withMessages([
                'store_id' => 'Products can only be managed in active stores.',
            ]);
        }
    }

    /**
     * Validate category and brand references.
     */
    
    private function validateReferences(array $data): void
    {
        if (
            array_key_exists('category_id', $data) &&
            $data['category_id'] !== null
        ) {
            $category = Category::find($data['category_id']);

            if (! $category || ! $category->is_active) {
                throw ValidationException::withMessages([
                    'category_id' => 'Selected category is invalid or inactive.',
                ]);
            }
        }

        if (
            array_key_exists('brand_id', $data) &&
            $data['brand_id'] !== null
        ) {
            $brand = Brand::find($data['brand_id']);

            if (! $brand || ! $brand->is_active) {
                throw ValidationException::withMessages([
                    'brand_id' => 'Selected brand is invalid or inactive.',
                ]);
            }
        }
    }

    /**
     * Generate unique slug per store.
     */
    private function generateUniqueSlug(
        int $storeId,
        string $name,
        ?int $ignoreProductId = null
    ): string {
        $baseSlug = Str::slug($name);

        if ($baseSlug === '') {
            $baseSlug = 'product';
        }

        $slug = $baseSlug;
        $counter = 1;

        while (
            Product::withTrashed()
                ->where('store_id', $storeId)
                ->where('slug', $slug)
                ->when(
                    $ignoreProductId,
                    fn ($query) => $query->where(
                        'id',
                        '!=',
                        $ignoreProductId
                    )
                )
                ->exists()
        ) {
            $slug = $baseSlug . '-' . $counter++;
        }

        return $slug;
    }
}
