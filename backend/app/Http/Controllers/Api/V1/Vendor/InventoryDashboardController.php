<?php

namespace App\Http\Controllers\Api\V1\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Modules\Inventory\Services\InventoryDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InventoryDashboardController extends Controller
{
    public function __construct(
        protected InventoryDashboardService $dashboardService
    ) {}

    /**
     * Get vendor inventory dashboard summary.
     */
    public function summary(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer', 'exists:stores,id'],
        ]);

        $store = $this->getAuthorizedStore(
            $data['store_id'],
            $request
        );

        $summary = $this->dashboardService->getSummary($store->id);

        return response()->json([
            'message' => 'Vendor inventory dashboard summary retrieved successfully.',
            'data' => $summary,
        ]);
    }

    /**
     * Get vendor low stock inventory list.
     */
    public function lowStock(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer', 'exists:stores,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $store = $this->getAuthorizedStore(
            $data['store_id'],
            $request
        );

        $inventories = $this->dashboardService->getLowStock(
            $store->id,
            $data['per_page'] ?? 15
        );

        return response()->json([
            'message' => 'Vendor low stock inventories retrieved successfully.',
            'data' => $inventories,
        ]);
    }

    /**
     * Get store after validating vendor access.
     */
    private function getAuthorizedStore(
        int $storeId,
        Request $request
    ): Store {
        $user = $request->user();

        $store = Store::findOrFail($storeId);

        $isOwner = (int) $store->owner_id === (int) $user->id;

        $isManager = $store->members()
            ->where('user_id', $user->id)
            ->where('role', 'manager')
            ->where('status', 'active')
            ->exists();

        if (! $isOwner && ! $isManager) {
            abort(403, 'You do not have access to this store.');
        }

        if ($store->status !== 'active') {
            abort(403, 'This store is not active.');
        }

        return $store;
    }
}
