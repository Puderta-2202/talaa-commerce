<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreProductRequest;
use App\Http\Requests\UpdateProductRequest;
use App\Models\Product;
use App\Modules\Catalog\Services\ProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function __construct(
        protected ProductService $productService
    ) {}

    /**
     * List products belonging to accessible stores.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = Product::query()
            ->with([
                'store',
                'category',
                'brand',
                'primaryImage',
            ]);

        // Admin can view products across stores.
        if (
            ! $user->hasRole('super_admin') &&
            ! $user->hasRole('admin') &&
            ! $user->hasRole('staff')
        ) {
            $query->whereHas('store', function ($storeQuery) use ($user) {
                $storeQuery->where('owner_id', $user->id)
                    ->orWhereHas('members', function ($memberQuery) use ($user) {
                        $memberQuery->where('user_id', $user->id)
                            ->where('role', 'manager')
                            ->where('status', 'active');
                    });
            });
        }

        if ($request->filled('store_id')) {
            $query->where('store_id', $request->input('store_id'));
        }

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->input('category_id'));
        }

        if ($request->filled('brand_id')) {
            $query->where('brand_id', $request->input('brand_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('search')) {
            $search = $request->input('search');

            $query->where(function ($q) use ($search) {
                $q->where('name', 'ILIKE', "%{$search}%")
                    ->orWhere('sku', 'ILIKE', "%{$search}%");
            });
        }

        $products = $query
            ->latest()
            ->paginate(15);

        return response()->json($products);
    }

    /**
     * Create product.
     */
    public function store(StoreProductRequest $request): JsonResponse
    {
        $product = $this->productService->create(
            $request->validated(),
            $request->user()
        );

        return response()->json([
            'message' => 'Product created successfully.',
            'data' => $product->load([
                'store',
                'category',
                'brand',
                'creator',
            ]),
        ], 201);
    }

    /**
     * Show product detail.
     */
    public function show(Request $request, Product $product): JsonResponse
    {
        $user = $request->user();

        if (
            ! $user->hasRole('super_admin') &&
            ! $user->hasRole('admin') &&
            ! $user->hasRole('staff')
        ) {
            $store = $product->store;

            $isOwner = (int) $store->owner_id === (int) $user->id;

            $isManager = $store->members()
                ->where('user_id', $user->id)
                ->where('role', 'manager')
                ->where('status', 'active')
                ->exists();

            abort_unless($isOwner || $isManager, 403);
        }

        return response()->json([
            'data' => $product->load([
                'store',
                'category',
                'brand',
                'creator',
                'images',
                'primaryImage',
            ]),
        ]);
    }

    /**
     * Update product.
     */
    public function update(
        UpdateProductRequest $request,
        Product $product
    ): JsonResponse {
        $product = $this->productService->update(
            $product,
            $request->validated(),
            $request->user()
        );

        return response()->json([
            'message' => 'Product updated successfully.',
            'data' => $product,
        ]);
    }

    /**
     * Soft delete product.
     */
    public function destroy(
        Request $request,
        Product $product
    ): JsonResponse {
        $this->productService->delete(
            $product,
            $request->user()
        );

        return response()->json([
            'message' => 'Product deleted successfully.',
        ]);
    }
}
