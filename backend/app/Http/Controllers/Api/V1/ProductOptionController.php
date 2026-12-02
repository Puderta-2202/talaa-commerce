<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreProductOptionRequest;
use App\Http\Requests\UpdateProductOptionRequest;
use App\Models\Product;
use App\Models\ProductOption;
use App\Modules\Catalog\Services\ProductVariantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductOptionController extends Controller
{
    public function __construct(
        protected ProductVariantService $productVariantService
    ) {}

    /**
     * Display all options belonging to a product.
     */
    public function index(
        Request $request,
        Product $product
    ): JsonResponse {
        $options = $this->productVariantService->getOptions(
            $product,
            $request->user()
        );

        return response()->json([
            'message' => 'Product options retrieved successfully.',
            'data' => $options,
        ]);
    }

    /**
     * Store a new product option.
     */
    public function store(
        StoreProductOptionRequest $request,
        Product $product
    ): JsonResponse {
        $option = $this->productVariantService->createOption(
            $product,
            $request->validated(),
            $request->user()
        );

        return response()->json([
            'message' => 'Product option created successfully.',
            'data' => $option->load('values'),
        ], 201);
    }

    /**
     * Update an existing product option.
     */
    public function update(
        UpdateProductOptionRequest $request,
        ProductOption $option
    ): JsonResponse {
        $option = $this->productVariantService->updateOption(
            $option,
            $request->validated(),
            $request->user()
        );

        return response()->json([
            'message' => 'Product option updated successfully.',
            'data' => $option->load('values'),
        ]);
    }

    /**
     * Delete a product option.
     */
    public function destroy(
        Request $request,
        ProductOption $option
    ): JsonResponse {
        $this->productVariantService->deleteOption(
            $option,
            $request->user()
        );

        return response()->json([
            'message' => 'Product option deleted successfully.',
        ]);
    }
}
