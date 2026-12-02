<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\UploadProductImageRequest;
use App\Http\Requests\ReorderProductImagesRequest;
use App\Models\Product;
use App\Models\ProductImage;
use App\Modules\Catalog\Services\ProductImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductImageController extends Controller
{
    public function __construct(
        protected ProductImageService $productImageService
    ) {}
    
    /**
     * Display product images.
     */
    public function index(
        Request $request,
        Product $product
    ): JsonResponse {
        $images = $this->productImageService->getImages(
            $product,
            $request->user()
        );

        return response()->json([
            'data' => $images,
        ]);
    }

    /**
     * Upload product images.
     */
    public function store(
        UploadProductImageRequest $request,
        Product $product
    ): JsonResponse {
        $images = $this->productImageService->upload(
            $product,
            $request->file('images'),
            $request->user()
        );

        return response()->json([
            'message' => 'Product images uploaded successfully.',
            'data' => $images,
        ], 201);
    }

    /**
     * Set primary product image.
     */
    public function setPrimary(
        Request $request,
        Product $product,
        ProductImage $image
    ): JsonResponse {
        $image = $this->productImageService->setPrimary(
            $product,
            $image,
            $request->user()
        );

        return response()->json([
            'message' => 'Primary image updated successfully.',
            'data' => $image,
        ]);
    }

    /**
     * Reorder product images.
     */
    public function reorder(
        ReorderProductImagesRequest $request,
        Product $product
    ): JsonResponse {
        $this->productImageService->reorder(
            $product,
            $request->validated('image_ids'),
            $request->user()
        );

        return response()->json([
            'message' => 'Product images reordered successfully.',
            'data' => $product->images()->get(),
        ]);
    }

    /**
     * Delete product image.
     */
    public function destroy(
        Request $request,
        Product $product,
        ProductImage $image
    ): JsonResponse {
        $this->productImageService->delete(
            $product,
            $image,
            $request->user()
        );

        return response()->json([
            'message' => 'Product image deleted successfully.',
        ]);
    }
}
