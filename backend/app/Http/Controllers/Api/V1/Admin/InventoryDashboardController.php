<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Services\InventoryDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InventoryDashboardController extends Controller
{
    public function __construct(
        protected InventoryDashboardService $dashboardService
    ) {}

    /**
     * Get global inventory dashboard summary.
     */
    public function summary(): JsonResponse
    {
        $summary = $this->dashboardService->getSummary();

        return response()->json([
            'message' => 'Inventory dashboard summary retrieved successfully.',
            'data' => $summary,
        ]);
    }

    /**
     * Get global low stock inventory list.
     */
    public function lowStock(Request $request): JsonResponse
    {
        $data = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $inventories = $this->dashboardService->getLowStock(
            null,
            $data['per_page'] ?? 15
        );

        return response()->json([
            'message' => 'Low stock inventories retrieved successfully.',
            'data' => $inventories,
        ]);
    }
}
