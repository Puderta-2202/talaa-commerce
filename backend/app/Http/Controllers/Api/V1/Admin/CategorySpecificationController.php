<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\CategorySpecification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CategorySpecificationController extends Controller
{
    /**
     * Display specifications for a category.
     */
    public function index(Request $request): JsonResponse
    {
        $query = CategorySpecification::query()
            ->with('category:id,name,slug');

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->integer('category_id'));
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->filled('search')) {
            $search = $request->input('search');

            $query->where('name', 'ILIKE', "%{$search}%");
        }

        $specifications = $query
            ->orderBy('category_id')
            ->orderBy('sort_order')
            ->paginate(15);

        return response()->json([
            'message' => 'Category specifications retrieved successfully.',
            'data' => $specifications,
        ]);
    }

    /**
     * Store a new category specification.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => [
                'required',
                'integer',
                'exists:categories,id',
            ],
            'name' => [
                'required',
                'string',
                'max:150',
            ],
            'input_type' => [
                'required',
                Rule::in([
                    'text',
                    'number',
                    'select',
                    'boolean',
                ]),
            ],
            'options' => [
                'nullable',
                'array',
                'required_if:input_type,select',
            ],
            'options.*' => [
                'required',
                'string',
                'max:150',
                'distinct',
            ],
            'unit' => [
                'nullable',
                'string',
                'max:30',
            ],
            'is_required' => [
                'sometimes',
                'boolean',
            ],
            'is_filterable' => [
                'sometimes',
                'boolean',
            ],
            'sort_order' => [
                'sometimes',
                'integer',
                'min:0',
            ],
            'is_active' => [
                'sometimes',
                'boolean',
            ],
        ]);

        $category = Category::findOrFail(
            $validated['category_id']
        );

        $exists = $category->specifications()
            ->whereRaw('LOWER(name) = LOWER(?)', [
                trim($validated['name']),
            ])
            ->exists();

        if ($exists) {
            return response()->json([
                'message' => 'Specification name already exists in this category.',
            ], 422);
        }

        $specification = $category->specifications()->create([
            ...$validated,
            'name' => trim($validated['name']),
        ]);

        return response()->json([
            'message' => 'Category specification created successfully.',
            'data' => $specification->load('category:id,name,slug'),
        ], 201);
    }

    /**
     * Display a specific category specification.
     */
    public function show(
        CategorySpecification $categorySpecification
    ): JsonResponse {
        return response()->json([
            'message' => 'Category specification retrieved successfully.',
            'data' => $categorySpecification->load(
                'category:id,name,slug'
            ),
        ]);
    }

    /**
     * Update a category specification.
     */
    public function update(
        Request $request,
        CategorySpecification $categorySpecification
    ): JsonResponse {
        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:150',
            ],
            'input_type' => [
                'sometimes',
                'required',
                Rule::in([
                    'text',
                    'number',
                    'select',
                    'boolean',
                ]),
            ],
            'options' => [
                'sometimes',
                'nullable',
                'array',
            ],
            'options.*' => [
                'required',
                'string',
                'max:150',
                'distinct',
            ],
            'unit' => [
                'sometimes',
                'nullable',
                'string',
                'max:30',
            ],
            'is_required' => [
                'sometimes',
                'boolean',
            ],
            'is_filterable' => [
                'sometimes',
                'boolean',
            ],
            'sort_order' => [
                'sometimes',
                'integer',
                'min:0',
            ],
            'is_active' => [
                'sometimes',
                'boolean',
            ],
        ]);

        $name = trim(
            $validated['name'] ?? $categorySpecification->name
        );

        $exists = CategorySpecification::query()
            ->where('category_id', $categorySpecification->category_id)
            ->whereKeyNot($categorySpecification->id)
            ->whereRaw('LOWER(name) = LOWER(?)', [$name])
            ->exists();

        if ($exists) {
            return response()->json([
                'message' => 'Specification name already exists in this category.',
            ], 422);
        }

        $validated['name'] = $name;

        $categorySpecification->update($validated);

        return response()->json([
            'message' => 'Category specification updated successfully.',
            'data' => $categorySpecification->fresh(
                'category:id,name,slug'
            ),
        ]);
    }

    /**
     * Delete a category specification.
     */
    public function destroy(
        CategorySpecification $categorySpecification
    ): JsonResponse {
        if ($categorySpecification->productSpecifications()->exists()) {
            return response()->json([
                'message' => 'Cannot delete a specification template that is used by products.',
            ], 422);
        }

        $categorySpecification->delete();

        return response()->json([
            'message' => 'Category specification deleted successfully.',
        ]);
    }
}
