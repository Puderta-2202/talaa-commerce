<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreProductOptionValueRequest;
use App\Http\Requests\UpdateProductOptionValueRequest;
use App\Models\ProductOption;
use App\Models\ProductOptionValue;
use App\Modules\Catalog\Services\ProductVariantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductOptionValueController extends Controller
{
    public function __construct(
        protected ProductVariantService $productVariantService
    ) {}

    /**
     * Display all values belonging to an option.
     */
    public function index(
        Request $request,
        ProductOption $option
    ): JsonResponse {
        $values = $this->productVariantService->getOptionValues(
            $option,
            $request->user()
        );

        return response()->json([
            'message' => 'Product option values retrieved successfully.',
            'data' => $values,
        ]);
    }

    /**
     * Store a new option value.
     */
    public function store(
        StoreProductOptionValueRequest $request,
        ProductOption $option
    ): JsonResponse {
        $value = $this->productVariantService->createOptionValue(
            $option,
            $request->validated(),
            $request->user()
        );

        return response()->json([
            'message' => 'Product option value created successfully.',
            'data' => $value,
        ], 201);
    }

    /**
     * Update an existing option value.
     */
    public function update(
        UpdateProductOptionValueRequest $request,
        ProductOptionValue $optionValue
    ): JsonResponse {
        $value = $this->productVariantService->updateOptionValue(
            $optionValue,
            $request->validated(),
            $request->user()
        );

        return response()->json([
            'message' => 'Product option value updated successfully.',
            'data' => $value,
        ]);
    }

    /**
     * Delete an option value.
     */
    public function destroy(
        Request $request,
        ProductOptionValue $optionValue
    ): JsonResponse {
        $this->productVariantService->deleteOptionValue(
            $optionValue,
            $request->user()
        );

        return response()->json([
            'message' => 'Product option value deleted successfully.',
        ]);
    }
}
