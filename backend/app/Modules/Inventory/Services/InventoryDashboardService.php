<?php

namespace App\Modules\Inventory\Services;

use App\Models\Inventory;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class InventoryDashboardService
{
    /**
     * Get inventory dashboard summary.
     *
     * @param int|null $storeId
     * @return array
     */
    public function getSummary(?int $storeId = null): array
    {
        $query = Inventory::query()
            ->where('track_inventory', true);

        if ($storeId !== null) {
            $query->where('store_id', $storeId);
        }

        $totalInventory = (clone $query)->count();

        $totalPhysicalStock = (clone $query)
            ->sum('quantity');

        $totalReservedStock = (clone $query)
            ->sum('reserved_quantity');

        $totalAvailableStock = (clone $query)
            ->selectRaw(
                'COALESCE(SUM(quantity - reserved_quantity), 0) as total'
            )
            ->value('total');

        $totalOutOfStock = (clone $query)
            ->whereRaw('(quantity - reserved_quantity) <= 0')
            ->count();

        $totalLowStock = (clone $query)
            ->whereRaw(
                '(quantity - reserved_quantity) > 0
                AND (quantity - reserved_quantity) <= low_stock_threshold'
            )
            ->count();

        return [
            'total_inventory' => $totalInventory,
            'total_physical_stock' => (int) $totalPhysicalStock,
            'total_reserved_stock' => (int) $totalReservedStock,
            'total_available_stock' => (int) $totalAvailableStock,
            'total_low_stock' => $totalLowStock,
            'total_out_of_stock' => $totalOutOfStock,
        ];
    }

    /**
     * Get low stock inventory list.
     */
    public function getLowStock(
        ?int $storeId = null,
        int $perPage = 15
    ): LengthAwarePaginator {
        return Inventory::query()
            ->with([
                'product:id,name,sku,product_type',
                'variant:id,product_id,sku,price',
                'store:id,name',
            ])
            ->where('track_inventory', true)
            ->when(
                $storeId !== null,
                fn ($query) => $query->where('store_id', $storeId)
            )
            ->whereRaw(
                '(quantity - reserved_quantity) > 0
                AND (quantity - reserved_quantity) <= low_stock_threshold'
            )
            ->orderByRaw('(quantity - reserved_quantity) ASC')
            ->paginate($perPage);
    }
}
