<?php

namespace App\Modules\Catalog\Services;

use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductOptionValue;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;

class ProductVariantService
{
    /*
    |--------------------------------------------------------------------------
    | Product Option Management
    |--------------------------------------------------------------------------
    */

    public function createOption(
        Product $product,
        array $data,
        User $user
    ): ProductOption {
        $this->validateProductAccess($product, $user);

        return DB::transaction(function () use ($product, $data) {
            $product->lockForUpdate()->first();

            $exists = $product->options()
                ->whereRaw('LOWER(name) = ?', [
                    mb_strtolower(trim($data['name'])),
                ])
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages([
                    'name' => 'This option already exists for this product.',
                ]);
            }

            return $product->options()->create([
                'name' => trim($data['name']),
                'sort_order' => $data['sort_order'] ?? 0,
            ]);
        });
    }

    public function updateOption(
        ProductOption $option,
        array $data,
        User $user
    ): ProductOption {
        $product = $option->product;

        $this->validateProductAccess($product, $user);

        return DB::transaction(function () use ($option, $data) {
            $product = $option->product()
                ->lockForUpdate()
                ->firstOrFail();

            if (isset($data['name'])) {
                $exists = $product->options()
                    ->where('id', '!=', $option->id)
                    ->whereRaw('LOWER(name) = ?', [
                        mb_strtolower(trim($data['name'])),
                    ])
                    ->exists();

                if ($exists) {
                    throw ValidationException::withMessages([
                        'name' => 'This option name already exists.',
                    ]);
                }
            }

            $option->update([
                'name' => isset($data['name'])
                    ? trim($data['name'])
                    : $option->name,
                'sort_order' => $data['sort_order']
                    ?? $option->sort_order,
            ]);

            return $option->refresh();
        });
    }

    public function deleteOption(
        ProductOption $option,
        User $user
    ): void {
        $product = $option->product;

        $this->validateProductAccess($product, $user);

        DB::transaction(function () use ($option) {
            $product = $option->product()
                ->lockForUpdate()
                ->firstOrFail();

            $isUsed = ProductVariantOptionValue::query()
                ->whereIn(
                    'product_option_value_id',
                    $option->values()->select('id')
                )
                ->exists();

            if ($isUsed) {
                throw ValidationException::withMessages([
                    'option' => 'This option is used by existing variants. Remove or update those variants first.',
                ]);
            }

            $option->delete();
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Product Variant Management
    |--------------------------------------------------------------------------
    */

    public function createVariant(
        Product $product,
        array $data,
        User $user
    ): ProductVariant {
        $this->validateProductAccess($product, $user);

        return DB::transaction(function () use ($product, $data) {
            $lockedProduct = Product::query()
                ->whereKey($product->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedProduct->product_type !== 'variable') {
                throw ValidationException::withMessages([
                    'product' => 'Variants can only be created for variable products.',
                ]);
            }

            $optionValueIds = collect($data['option_value_ids'])
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            if ($optionValueIds->count() !== count($data['option_value_ids'])) {
                throw ValidationException::withMessages([
                    'option_value_ids' => 'Duplicate option values are not allowed.',
                ]);
            }

            $optionValues = ProductOptionValue::query()
                ->with('option')
                ->whereIn('id', $optionValueIds)
                ->lockForUpdate()
                ->get();

            if ($optionValues->count() !== $optionValueIds->count()) {
                throw ValidationException::withMessages([
                    'option_value_ids' => 'One or more option values do not exist.',
                ]);
            }

            if ($optionValues->contains(
                fn ($value) => (int) $value->option->product_id !== (int) $lockedProduct->id
            )) {
                throw ValidationException::withMessages([
                    'option_value_ids' => 'All option values must belong to the same product.',
                ]);
            }

            $optionIds = $optionValues
                ->pluck('product_option_id');

            if ($optionIds->unique()->count() !== $optionIds->count()) {
                throw ValidationException::withMessages([
                    'option_value_ids' => 'Only one value per product option is allowed.',
                ]);
            }

            if ($optionIds->unique()->count() !== $lockedProduct->options()->count()) {
                throw ValidationException::withMessages([
                    'option_value_ids' => 'Every product option must have exactly one selected value.',
                ]);
            }

            $normalizedCombination = $optionValueIds
                ->sort()
                ->values()
                ->all();

            $existingVariants = ProductVariant::query()
                ->where('product_id', $lockedProduct->id)
                ->with('optionValues:id')
                ->get();

            $duplicateCombination = $existingVariants->contains(
                function ($variant) use ($normalizedCombination) {
                    return $variant->optionValues
                        ->pluck('id')
                        ->sort()
                        ->values()
                        ->all() === $normalizedCombination;
                }
            );

            if ($duplicateCombination) {
                throw ValidationException::withMessages([
                    'option_value_ids' => 'This variant combination already exists.',
                ]);
            }

            if ($data['compare_at_price'] !== null &&
                (float) $data['compare_at_price'] <= (float) $data['price']) {
                throw ValidationException::withMessages([
                    'compare_at_price' => 'Compare-at price must be greater than the selling price.',
                ]);
            }

            $sku = trim($data['sku']);

            $this->validateVariantSku(
                $lockedProduct,
                $sku
            );

            $this->validateVariantImage(
                $lockedProduct,
                $data['image_id'] ?? null
            );

            $variant = $lockedProduct->variants()->create([
                'sku' => $sku,
                'price' => $data['price'],
                'compare_at_price' => $data['compare_at_price'] ?? null,
                'weight' => $data['weight'] ?? null,
                'image_id' => $data['image_id'] ?? null,
                'is_active' => $data['is_active'] ?? true,
            ]);

            $variant->optionValues()->attach($optionValueIds->all());

            return $variant->load('optionValues.option');
        });
    }

    public function updateVariant(
        ProductVariant $variant,
        array $data,
        User $user
    ): ProductVariant {
        $product = $variant->product;

        $this->validateProductAccess($product, $user);

        return DB::transaction(function () use ($variant, $data) {
            $product = Product::query()
                ->whereKey($variant->product_id)
                ->lockForUpdate()
                ->firstOrFail();

            $variant = ProductVariant::query()
                ->where('product_id', $product->id)
                ->whereKey($variant->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (isset($data['option_value_ids'])) {
                $optionValueIds = collect($data['option_value_ids'])
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();

                if ($optionValueIds->count() !== count($data['option_value_ids'])) {
                    throw ValidationException::withMessages([
                        'option_value_ids' => 'Duplicate option values are not allowed.',
                    ]);
                }

                $optionValues = ProductOptionValue::query()
                    ->with('option')
                    ->whereIn('id', $optionValueIds)
                    ->lockForUpdate()
                    ->get();

                if ($optionValues->count() !== $optionValueIds->count()) {
                    throw ValidationException::withMessages([
                        'option_value_ids' => 'One or more option values do not exist.',
                    ]);
                }

                if ($optionValues->contains(
                    fn ($value) => (int) $value->option->product_id !== (int) $product->id
                )) {
                    throw ValidationException::withMessages([
                        'option_value_ids' => 'All option values must belong to this product.',
                    ]);
                }

                $optionIds = $optionValues->pluck('product_option_id');

                if ($optionIds->unique()->count() !== $optionIds->count()) {
                    throw ValidationException::withMessages([
                        'option_value_ids' => 'Only one value per option is allowed.',
                    ]);
                }

                if ($optionIds->unique()->count() !== $product->options()->count()) {
                    throw ValidationException::withMessages([
                        'option_value_ids' => 'Every product option must have exactly one selected value.',
                    ]);
                }

                $combination = $optionValueIds->sort()->values()->all();

                $duplicate = ProductVariant::query()
                    ->where('product_id', $product->id)
                    ->where('id', '!=', $variant->id)
                    ->with('optionValues:id')
                    ->get()
                    ->contains(fn ($item) => $item->optionValues
                        ->pluck('id')
                        ->sort()
                        ->values()
                        ->all() === $combination);

                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'option_value_ids' => 'This variant combination already exists.',
                    ]);
                }

                $variant->optionValues()->sync($optionValueIds->all());
            }

            $price = $data['price'] ?? $variant->price;
            $compareAtPrice = array_key_exists('compare_at_price', $data)
                ? $data['compare_at_price']
                : $variant->compare_at_price;

            if (
                $compareAtPrice !== null &&
                (float) $compareAtPrice <= (float) $price
            ) {
                throw ValidationException::withMessages([
                    'compare_at_price' => 'Compare-at price must be greater than the selling price.',
                ]);
            }

            $sku = trim($data['sku'] ?? $variant->sku);

            $imageId = array_key_exists('image_id', $data)
                ? $data['image_id']
                : $variant->image_id;

            $this->validateVariantSku(
                $product,
                $sku,
                (int) $variant->id
            );

            $this->validateVariantImage(
                $product,
                $imageId !== null ? (int) $imageId : null
            );

            $variant->update([
                'sku' => $sku,
                'price' => $price,
                'compare_at_price' => $compareAtPrice,
                'weight' => $data['weight'] ?? $variant->weight,
                'image_id' => $imageId,
                'is_active' => $data['is_active'] ?? $variant->is_active,
            ]);

            return $variant->refresh()->load('optionValues.option');
        });
    }

    public function deleteVariant(
        ProductVariant $variant,
        User $user
    ): void {
        $product = $variant->product;

        $this->validateProductAccess($product, $user);

        DB::transaction(function () use ($variant) {
            $product = Product::query()
                ->whereKey($variant->product_id)
                ->lockForUpdate()
                ->firstOrFail();

            $variant = ProductVariant::query()
                ->where('product_id', $product->id)
                ->whereKey($variant->id)
                ->lockForUpdate()
                ->firstOrFail();

            $variant->delete();
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Variant Data Validation
    |--------------------------------------------------------------------------
    */

    private function validateVariantSku(
        Product $product,
        string $sku,
        ?int $ignoreVariantId = null
    ): void {
        $storeId = $product->store_id;

        $productSkuExists = Product::query()
            ->where('store_id', $storeId)
            ->where('sku', $sku)
            ->exists();

        $variantSkuQuery = ProductVariant::query()
            ->whereHas('product', function ($query) use ($storeId) {
                $query->where('store_id', $storeId);
            })
            ->where('sku', $sku);

        if ($ignoreVariantId !== null) {
            $variantSkuQuery->where('id', '!=', $ignoreVariantId);
        }

        if ($productSkuExists || $variantSkuQuery->exists()) {
            throw ValidationException::withMessages([
                'sku' => 'This SKU is already used by another product or variant in this store.',
            ]);
        }
    }

    private function validateVariantImage(
        Product $product,
        ?int $imageId
    ): void {
        if ($imageId === null) {
            return;
        }

        $imageExists = $product->images()
            ->whereKey($imageId)
            ->exists();

        if (! $imageExists) {
            throw ValidationException::withMessages([
                'image_id' => 'The selected image does not belong to this product.',
            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Product Access Validation
    |--------------------------------------------------------------------------
    */

    private function validateProductAccess(
        Product $product,
        User $user
    ): void {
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

    public function getOptions(Product $product, User $user)
    {
        $this->validateProductAccess($product, $user);

        return $product->options()
            ->with('values')
            ->orderBy('sort_order')
            ->get();
    }

    public function getOptionValues(ProductOption $option, User $user)
    {
        $this->validateProductAccess($option->product, $user);

        return $option->values()
            ->orderBy('sort_order')
            ->get();
    }

    public function getVariants(Product $product, User $user)
    {
        $this->validateProductAccess($product, $user);

        return $product->variants()
            ->with([
                'optionValues.option',
                'image',
            ])
            ->orderBy('id')
            ->get();
    }

    public function createOptionValue(
        ProductOption $option,
        array $data,
        User $user
    ): ProductOptionValue {
        $this->validateProductAccess($option->product, $user);

        return DB::transaction(function () use ($option, $data) {
            $product = Product::query()
                ->whereKey($option->product_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedOption = $product->options()
                ->whereKey($option->id)
                ->lockForUpdate()
                ->firstOrFail();

            $value = trim($data['value']);

            $exists = $lockedOption->values()
                ->whereRaw('LOWER(value) = LOWER(?)', [$value])
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages([
                    'value' => [
                        'This value already exists in this product option.',
                    ],
                ]);
            }

            return $lockedOption->values()->create([
                'value' => $value,
                'sort_order' => $data['sort_order'] ?? 0,
            ]);
        });
    }

}
