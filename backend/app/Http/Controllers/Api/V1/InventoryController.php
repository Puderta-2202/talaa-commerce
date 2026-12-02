<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Modules\Inventory\Services\InventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class InventoryController extends Controller
{
    public function __construct(
        protected InventoryService $inventoryService
    ) {}

    /**
     * List inventories.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $isAdmin = $user->hasRole('super_admin') ||
            $user->hasRole('admin');

        $query = Inventory::query()
            ->with([
                'product:id,name,sku,product_type',
                'variant:id,product_id,sku,price',
                'store:id,name',
            ]);

        if (! $isAdmin) {
            $storeIds = \App\Models\Store::query()
                ->where(function ($query) use ($user) {
                    $query->where('owner_id', $user->id)
                        ->orWhereHas('members', function ($memberQuery) use ($user) {
                            $memberQuery
                                ->where('user_id', $user->id)
                                ->where('role', 'manager')
                                ->where('status', 'active');
                        });
                })
                ->where('status', 'active')
                ->pluck('id');

            $query->whereIn('store_id', $storeIds);
        }

        $inventories = $query
            ->when($request->filled('store_id'), function ($query) use ($request) {
                $query->where('store_id', $request->integer('store_id'));
            })
            ->when($request->filled('product_id'), function ($query) use ($request) {
                $query->where('product_id', $request->integer('product_id'));
            })
            ->when($request->boolean('low_stock'), function ($query) {
                $query->whereRaw(
                    '(quantity - reserved_quantity) <= low_stock_threshold'
                );
            })
            ->latest()
            ->paginate(15);

        return response()->json([
            'message' => 'Inventories retrieved successfully.',
            'data' => $inventories,
        ]);
    }

    /**
     * Inventory detail.
     */
    public function show(Inventory $inventory): JsonResponse
    {
        $this->inventoryService->validateInventoryAccess(
            $inventory,
            request()->user()
        );

        $inventory->load([
            'product',
            'variant',
            'store',
        ]);

        return response()->json([
            'message' => 'Inventory retrieved successfully.',
            'data' => $inventory,
            'available_quantity' => $inventory->available_quantity,
            'is_low_stock' => $inventory->is_low_stock,
        ]);
    }

    /**
     * Create inventory for simple product.
     */
    public function storeProduct(Request $request, Product $product): JsonResponse
    {
        $this->inventoryService->validateProductAccess(
            $product,
            $request->user()
        );

        $data = $request->validate([
            'quantity' => ['sometimes', 'integer', 'min:0'],
            'low_stock_threshold' => ['sometimes', 'integer', 'min:0'],
        ]);

        $inventory = $this->inventoryService->createForProduct(
            $product,
            $data['quantity'] ?? 0,
            $data['low_stock_threshold'] ?? 5
        );

        return response()->json([
            'message' => 'Product inventory created successfully.',
            'data' => $inventory,
        ], 201);
    }

    /**
     * Create inventory for product variant.
     */
    public function storeVariant(Request $request, ProductVariant $variant): JsonResponse
    {
        $this->inventoryService->validateVariantAccess(
            $variant,
            $request->user()
        );

        $data = $request->validate([
            'quantity' => ['sometimes', 'integer', 'min:0'],
            'low_stock_threshold' => ['sometimes', 'integer', 'min:0'],
        ]);

        $inventory = $this->inventoryService->createForVariant(
            $variant,
            $data['quantity'] ?? 0,
            $data['low_stock_threshold'] ?? 5
        );

        return response()->json([
            'message' => 'Variant inventory created successfully.',
            'data' => $inventory,
        ], 201);
    }

    /**
     * Add stock.
     */
    public function stockIn(Request $request, Inventory $inventory): JsonResponse
    {
        $this->inventoryService->validateInventoryAccess(
            $inventory,
            request()->user()
        );
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $movement = $this->inventoryService->stockIn(
            $inventory->id,
            $data['quantity'],
            $data['notes'] ?? null,
            $request->user()->id
        );

        return response()->json([
            'message' => 'Stock added successfully.',
            'data' => $movement,
        ]);
    }

    /**
     * Remove stock.
     */
    public function stockOut(Request $request, Inventory $inventory): JsonResponse
    {
        $this->inventoryService->validateInventoryAccess(
            $inventory,
            request()->user()
        );

        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $movement = $this->inventoryService->stockOut(
            $inventory->id,
            $data['quantity'],
            $data['notes'] ?? null,
            $request->user()->id
        );

        return response()->json([
            'message' => 'Stock removed successfully.',
            'data' => $movement,
        ]);
    }

    /**
     * Adjust physical stock.
     */
    public function adjust(Request $request, Inventory $inventory): JsonResponse
    {
        $this->inventoryService->validateInventoryAccess(
            $inventory,
            request()->user()
        );

        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $movement = $this->inventoryService->adjustStock(
            $inventory->id,
            $data['quantity'],
            $data['notes'] ?? null,
            $request->user()->id
        );

        return response()->json([
            'message' => 'Stock adjusted successfully.',
            'data' => $movement,
        ]);
    }

    /**
     * Reserve stock.
     */
    public function reserve(Request $request, Inventory $inventory): JsonResponse
    {
        $this->inventoryService->validateInventoryAccess(
            $inventory,
            request()->user()
        );
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $movement = $this->inventoryService->reserveStock(
            $inventory->id,
            $data['quantity'],
            $data['notes'] ?? null,
            $request->user()->id
        );

        return response()->json([
            'message' => 'Stock reserved successfully.',
            'data' => $movement,
        ]);
    }

    /**
     * Release reserved stock.
     */
    public function release(Request $request, Inventory $inventory): JsonResponse
    {
        $this->inventoryService->validateInventoryAccess(
            $inventory,
            request()->user()
        );
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $movement = $this->inventoryService->releaseStock(
            $inventory->id,
            $data['quantity'],
            $data['notes'] ?? null,
            $request->user()->id
        );

        return response()->json([
            'message' => 'Reservation released successfully.',
            'data' => $movement,
        ]);
    }

    /**
     * Inventory movement history.
     */
    public function movements(Inventory $inventory): JsonResponse
    {
        $this->inventoryService->validateInventoryAccess(
            $inventory,
            request()->user()
        );
        $movements = $this->inventoryService->getMovements(
            $inventory->id
        );

        return response()->json([
            'message' => 'Inventory movements retrieved successfully.',
            'data' => $movements,
        ]);
    }
}
