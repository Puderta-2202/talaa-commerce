<?php

namespace App\Modules\Catalog\Services;

use App\Models\Category;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Schema;

class CategoryService
{
    /**
     * Create a category.
     */
    public function create(array $data): Category
    {
        return DB::transaction(function () use ($data) {
            $this->validateParent($data['parent_id'] ?? null);

            $data['slug'] = $this->generateUniqueSlug($data['name']);

            return Category::create($data);
        });
    }

    /**
     * Update a category.
     */
    public function update(Category $category, array $data): Category
    {
        return DB::transaction(function () use ($category, $data) {
            $category = Category::query()
                ->lockForUpdate()
                ->findOrFail($category->id);

            if (array_key_exists('parent_id', $data)) {
                $this->validateParent(
                    $data['parent_id'],
                    $category
                );
            }

            if (
                isset($data['name']) &&
                $data['name'] !== $category->name
            ) {
                $data['slug'] = $this->generateUniqueSlug(
                    $data['name'],
                    $category->id
                );
            }

            $category->update($data);

            return $category->fresh(['parent', 'children']);
        });
    }

    /**
     * Delete a category.
     */
    public function delete(Category $category): void
    {
        DB::transaction(function () use ($category) {
            $category = Category::query()
                ->lockForUpdate()
                ->findOrFail($category->id);

            if ($category->children()->exists()) {
                throw ValidationException::withMessages([
                    'category' => [
                        'Cannot delete a category that has child categories.',
                    ],
                ]);
            }

            if (
                Schema::hasTable('products') &&
                DB::table('products')
                    ->where('category_id', $category->id)
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'category' => [
                        'Cannot delete a category that has products.',
                    ],
                ]);
            }

            $category->delete();
        });
    }

    /**
     * Validate parent category.
     */
    private function validateParent(
        ?int $parentId,
        ?Category $category = null
    ): void {
        if ($parentId === null) {
            return;
        }

        $parent = Category::find($parentId);

        if (!$parent) {
            throw ValidationException::withMessages([
                'parent_id' => ['Parent category does not exist.'],
            ]);
        }

        if (!$parent->is_active) {
            throw ValidationException::withMessages([
                'parent_id' => ['Parent category must be active.'],
            ]);
        }

        if ($category && $parent->id === $category->id) {
            throw ValidationException::withMessages([
                'parent_id' => ['A category cannot be its own parent.'],
            ]);
        }

        if (
            $category &&
            $category->descendants()
                ->where('id', $parent->id)
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'parent_id' => [
                    'A category cannot be moved under its own descendant.',
                ],
            ]);
        }
    }

    /**
     * Generate unique category slug.
     */
    private function generateUniqueSlug(
        string $name,
        ?int $ignoreId = null
    ): string {
        $baseSlug = Str::slug($name);

        if ($baseSlug === '') {
            $baseSlug = 'category';
        }

        $slug = $baseSlug;
        $counter = 1;

        while (
            Category::where('slug', $slug)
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
