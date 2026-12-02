<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreProductVariantRequest;
use App\Http\Requests\UpdateProductVariantRequest;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Modules\Catalog\Services\ProductVariantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductVariantController extends Controller
{
    
    public function __construct(
        protected ProductVariantService $productVariantService
    ) {}

    /**
     * Display all variants belonging to a product.
    */
    public function index(
        Request $request,
        Product $product
    ): JsonResponse {
        $variants = $this->productVariantService->getVariants(
            $product,
            $request->user()
        );

        return response()->json([
            'message' => 'Product variants retrieved successfully.',
            'data' => $variants,
        ]);
    }

    /**
     * Store a new product variant.
     */
    public function store(
        StoreProductVariantRequest $request,
        Product $product
    ): JsonResponse {
        $variant = $this->productVariantService->createVariant(
            $product,
            $request->validated(),
            $request->user()
        );

        return response()->json([
            'message' => 'Product variant created successfully.',
            'data' => $variant->load([
                'optionValues.option',
                'image',
            ]),
        ], 201);
    }

    /**
     * Display a specific product variant.
     */
    public function show(
        Request $request,
        Product $product,
        int $variant
    ): JsonResponse {
        $this->productVariantService->getVariants(
            $product,
            $request->user()
        );

        $productVariant = $product->variants()
            ->with([
                'optionValues.option',
                'image',
            ])
            ->findOrFail($variant);

        return response()->json([
            'message' => 'Product variant retrieved successfully.',
            'data' => $productVariant,
        ]);
    }

    /**
     * Update an existing product variant.
     */
    public function update(
        UpdateProductVariantRequest $request,
        Product $product,
        ProductVariant $variant
    ): JsonResponse {
        $variants = $this->productVariantService->getVariants(
            $product,
            $request->user()
        );

        abort_if(
            !$variants->contains('id', $variant->id),
            404,
            'Product variant not found.'
        );

        $updatedVariant = $this->productVariantService->updateVariant(
            $variant,
            $request->validated(),
            $request->user()
        );

        return response()->json([
            'message' => 'Product variant updated successfully.',
            'data' => $updatedVariant->load([
                'optionValues.option',
                'image',
            ]),
        ]);
    }

    /**
     * Delete an existing product variant.
     */
    public function destroy(
        Request $request,
        Product $product,
        ProductVariant $variant
    ): JsonResponse {
        $variants = $this->productVariantService->getVariants(
            $product,
            $request->user()
        );

        abort_if(
            !$variants->contains('id', $variant->id),
            404,
            'Product variant not found.'
        );

        $this->productVariantService->deleteVariant(
            $variant,
            $request->user()
        );

        return response()->json([
            'message' => 'Product variant deleted successfully.',
        ]);
    }

}
