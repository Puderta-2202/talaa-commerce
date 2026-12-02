<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductSpecification;
use App\Models\CategorySpecification;
use App\Modules\Catalog\Services\ProductImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductSpecificationController extends Controller
{
    public function templates(Request $request, Product $product): JsonResponse
    {
        $this->getAuthorizedSpecifications($product, $request);

        $templates = CategorySpecification::query()
            ->where('category_id', $product->category_id)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Product specification templates retrieved successfully.',
            'data' => $templates,
        ]);
    }

    /**
     * Display product specifications.
     */
    public function index(
        Request $request,
        Product $product
    ): JsonResponse {
        $specifications = $this->getAuthorizedSpecifications(
            $product,
            $request
        );

        return response()->json([
            'message' => 'Product specifications retrieved successfully.',
            'data' => $specifications,
        ]);
    }

    /**
     * Store or update product specifications.
     */
    public function store(
        Request $request,
        Product $product
    ): JsonResponse {
        $this->getAuthorizedSpecifications($product, $request);

        $validated = $request->validate([
            'specifications' => ['required', 'array', 'min:1'],
            'specifications.*.category_specification_id' => [
                'nullable',
                'integer',
                'exists:category_specifications,id',
            ],
            'specifications.*.name' => [
                'required',
                'string',
                'max:150',
            ],
            'specifications.*.value' => [
                'required',
                'string',
                'max:10000',
            ],
            'specifications.*.unit' => [
                'nullable',
                'string',
                'max:30',
            ],
            'specifications.*.sort_order' => [
                'sometimes',
                'integer',
                'min:0',
            ],
        ]);

        $saved = DB::transaction(function () use (
            $product,
            $validated
        ) {
            $lockedProduct = Product::query()
                ->whereKey($product->id)
                ->lockForUpdate()
                ->firstOrFail();

            $categoryId = $lockedProduct->category_id;

            foreach ($validated['specifications'] as $item) {
                $templateId = $item['category_specification_id'] ?? null;

                $template = null;

                if ($templateId !== null) {
                    $template = CategorySpecification::query()
                        ->whereKey($templateId)
                        ->where('category_id', $categoryId)
                        ->where('is_active', true)
                        ->first();

                    if (!$template) {
                        throw ValidationException::withMessages([
                            'specifications' => [
                                'Invalid or inactive category specification.',
                            ],
                        ]);
                    }

                    $this->validateTemplateValue(
                        $template,
                        $item['value']
                    );
                }

                $name = $template
                    ? $template->name
                    : trim($item['name']);

                $unit = $template
                    ? $template->unit
                    : ($item['unit'] ?? null);

                ProductSpecification::updateOrCreate(
                    [
                        'product_id' => $lockedProduct->id,
                        'category_specification_id' => $template?->id,
                        'name' => $name,
                    ],
                    [
                        'value' => $item['value'],
                        'unit' => $unit,
                        'sort_order' => $item['sort_order'] ?? 0,
                    ]
                );
            }

            return $lockedProduct->specifications()
                ->with('categorySpecification')
                ->orderBy('sort_order')
                ->get();
        });

        return response()->json([
            'message' => 'Product specifications saved successfully.',
            'data' => $saved,
        ], 201);
    }

    /**
     * Update a product specification.
     */
    public function update(
        Request $request,
        Product $product,
        ProductSpecification $specification
    ): JsonResponse {
        $this->getAuthorizedSpecifications($product, $request);

        if ((int) $specification->product_id !== (int) $product->id) {
            abort(404, 'Product specification not found.');
        }

        $validated = $request->validate([
            'value' => ['sometimes', 'required', 'string', 'max:10000'],
            'unit' => ['sometimes', 'nullable', 'string', 'max:30'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);

        if (
            array_key_exists('value', $validated)
            && $specification->category_specification_id !== null
        ) {
            $template = CategorySpecification::find(
                $specification->category_specification_id
            );

            if ($template) {
                $this->validateTemplateValue(
                    $template,
                    $validated['value']
                );
            }
        }

        $specification->update($validated);

        return response()->json([
            'message' => 'Product specification updated successfully.',
            'data' => $specification->fresh('categorySpecification'),
        ]);
    }

    /**
     * Delete a product specification.
     */
    public function destroy(
        Request $request,
        Product $product,
        ProductSpecification $specification
    ): JsonResponse {
        $this->getAuthorizedSpecifications($product, $request);

        if ($specification->product_id !== $product->id) {
            abort(404, 'Product specification not found.');
        }

        $specification->delete();

        return response()->json([
            'message' => 'Product specification deleted successfully.',
        ]);
    }

    /**
     * Retrieve specifications after checking product access.
     */
    private function getAuthorizedSpecifications(
        Product $product,
        Request $request
    ) {
        app(ProductImageService::class)->getImages(
            $product,
            $request->user()
        );

        return $product->specifications()
            ->with('categorySpecification')
            ->orderBy('sort_order')
            ->get();
    }

    /**
     * Validate a value against its category template.
     */
    private function validateTemplateValue(
        CategorySpecification $template,
        string $value
    ): void {
        if ($template->input_type === 'select') {
            $options = $template->options ?? [];

            if (!in_array($value, $options, true)) {
                throw ValidationException::withMessages([
                    'value' => [
                        'The selected value is not available in the specification template.',
                    ],
                ]);
            }
        }

        if (
            $template->input_type === 'number'
            && !is_numeric($value)
        ) {
            throw ValidationException::withMessages([
                'value' => [
                    'The specification value must be numeric.',
                ],
            ]);
        }

        if ($template->input_type === 'boolean'
            && !in_array($value, ['0', '1', 'true', 'false'], true)
        ) {
            throw ValidationException::withMessages([
                'value' => [
                    'The specification value must be boolean.',
                ],
            ]);
        }
    }
}