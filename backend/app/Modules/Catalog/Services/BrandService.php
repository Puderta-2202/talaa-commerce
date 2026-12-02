<?php

namespace App\Modules\Catalog\Services;

use App\Models\Brand;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BrandService
{
    /**
     * Create a brand.
     */
    public function create(array $data): Brand
    {
        $data['slug'] = $this->generateUniqueSlug($data['name']);

        return Brand::create($data);
    }

    /**
     * Update a brand.
     */
    public function update(Brand $brand, array $data): Brand
    {
        return DB::transaction(function () use ($brand, $data) {
            $brand = Brand::query()
                ->lockForUpdate()
                ->findOrFail($brand->id);

            if (
                isset($data['name']) &&
                $data['name'] !== $brand->name
            ) {
                $data['slug'] = $this->generateUniqueSlug(
                    $data['name'],
                    $brand->id
                );
            }

            $brand->update($data);

            return $brand->fresh();
        });
    }

    /**
     * Delete a brand.
     */
    public function delete(Brand $brand): void
    {
        DB::transaction(function () use ($brand) {
            $brand = Brand::query()
                ->lockForUpdate()
                ->findOrFail($brand->id);

            if (
                Schema::hasTable('products') &&
                DB::table('products')
                    ->where('brand_id', $brand->id)
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'brand' => [
                        'Cannot delete a brand that has products.',
                    ],
                ]);
            }

            $brand->delete();
        });
    }

    /**
     * Generate a unique brand slug.
     */
    private function generateUniqueSlug(
        string $name,
        ?int $ignoreId = null
    ): string {
        $baseSlug = Str::slug($name);

        if ($baseSlug === '') {
            $baseSlug = 'brand';
        }

        $slug = $baseSlug;
        $counter = 1;

        while (
            Brand::where('slug', $slug)
                ->when(
                    $ignoreId,
                    fn ($query) => $query->where('id', '!=', $ignoreId)
                )
                ->exists()
        ) {
            $slug = $baseSlug . '-' . $counter;
            $counter++;
        }

        return $slug;
    }
}
