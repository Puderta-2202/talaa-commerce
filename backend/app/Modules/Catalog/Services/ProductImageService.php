<?php

namespace App\Modules\Catalog\Services;

use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ProductImageService
{
    /**
     * Upload multiple product images.
     */
    public function upload(
        Product $product,
        array $images,
        User $user
    ): array {
        $this->validateProductAccess($product, $user);

        return DB::transaction(function () use (
            $product,
            $images
        ) {
            $uploadedImages = [];

            $hasPrimary = $product->images()
                ->where('is_primary', true)
                ->exists();

            foreach ($images as $index => $image) {
                if (! $image instanceof UploadedFile) {
                    continue;
                }

                $path = $image->store(
                    "products/{$product->id}",
                    'public'
                );

                $isPrimary = ! $hasPrimary && $index === 0;

                $productImage = $product->images()->create([
                    'image_path' => $path,
                    'is_primary' => $isPrimary,
                    'sort_order' => $product->images()->max('sort_order') + 1,
                ]);

                if ($isPrimary) {
                    $hasPrimary = true;
                }

                $uploadedImages[] = $productImage;
            }

            return $uploadedImages;
        });
    }

    /**
     * Set primary product image.
     */
    public function setPrimary(
        Product $product,
        ProductImage $image,
        User $user
    ): ProductImage {
        $this->validateProductAccess($product, $user);

        return DB::transaction(function () use ($product, $image) {
            $product = Product::query()
                ->whereKey($product->id)
                ->lockForUpdate()
                ->firstOrFail();

            $image = $product->images()
                ->whereKey($image->id)
                ->firstOrFail();

            $product->images()->update([
                'is_primary' => false,
            ]);

            $image->update([
                'is_primary' => true,
            ]);

            return $image->fresh();
        });
    }

    /**
     * Update image ordering.
     */
    public function reorder(
        Product $product,
        array $imageIds,
        User $user
    ): void {
        $this->validateProductAccess($product, $user);

        DB::transaction(function () use ($product, $imageIds) {
            $product = Product::query()
                ->whereKey($product->id)
                ->lockForUpdate()
                ->firstOrFail();

            $images = $product->images()
                ->whereIn('id', $imageIds)
                ->get();

            if ($images->count() !== count(array_unique($imageIds))) {
                throw ValidationException::withMessages([
                    'images' => 'One or more images do not belong to this product.',
                ]);
            }

            foreach ($imageIds as $index => $imageId) {
                $product->images()
                    ->whereKey($imageId)
                    ->update([
                        'sort_order' => $index,
                    ]);
            }
        });
    }

    /**
     * Delete product image.
     */
    public function delete(
        Product $product,
        ProductImage $image,
        User $user
    ): void {
        $this->validateProductAccess($product, $user);

        DB::transaction(function () use ($product, $image) {
            $image = $product->images()
                ->whereKey($image->id)
                ->firstOrFail();

            $wasPrimary = $image->is_primary;

            $imagePath = $image->image_path;

            $image->delete();

            if ($wasPrimary) {
                $nextImage = $product->images()
                    ->orderBy('sort_order')
                    ->first();

                if ($nextImage) {
                    $nextImage->update([
                        'is_primary' => true,
                    ]);
                }
            }

            DB::afterCommit(function () use ($imagePath) {
                Storage::disk('public')->delete($imagePath);
            });
        });
    }

    /**
     * Validate product ownership and store status.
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

    /**
     * Get product images after validating access.
     */
    public function getImages(
        Product $product,
        User $user
    ) {
        $this->validateProductAccess($product, $user);

        return $product->images()->get();
    }

}
