<?php

namespace App\Http\Controllers\Api\V1\Vendor;

use App\Http\Controllers\Controller;
use App\Http\Requests\VendorOrderProfitCostRequest;
use App\Http\Requests\VendorProfitAnalyticsRequest;
use App\Models\Order;
use App\Models\VendorOrderProfitCost;
use App\Modules\Order\Services\OrderAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class ProfitAnalyticsController extends Controller
{
    public function __construct(
        private readonly OrderAccessService $orderAccessService
    ) {}

    public function index(VendorProfitAnalyticsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $orders = $this->ordersQuery($request, $validated)
            ->with('profitCosts')
            ->orderByDesc('created_at')
            ->paginate((int) ($validated['per_page'] ?? 15));

        $orders->through(fn (Order $order): array => $this->presentOrder($order));

        return response()->json([
            'success' => true,
            'message' => 'Seller profit analytics retrieved successfully.',
            'data' => $orders,
            'currency' => 'IDR',
            'amount_unit' => 'whole_idr',
        ]);
    }

    public function settlements(VendorProfitAnalyticsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $query = $this->ordersQuery($request, $validated)
            ->whereNotNull('seller_settlement_amount');
        $orders = (clone $query)
            ->with('profitCosts')
            ->orderByDesc('created_at')
            ->paginate((int) ($validated['per_page'] ?? 15));
        $totals = [
            'commission_idr' => 0,
            'service_fee_idr' => 0,
            'fixed_fee_idr' => 0,
            'seller_funded_discount_idr' => 0,
            'platform_funded_discount_idr' => 0,
            'estimated_settlement_idr' => 0,
            'cogs_idr' => 0,
            'packing_idr' => 0,
            'advertising_idr' => 0,
            'estimated_profit_idr' => 0,
        ];

        (clone $query)
            ->with('profitCosts')
            ->orderBy('id')
            ->chunkById(100, function ($chunk) use (&$totals): void {
                foreach ($chunk as $order) {
                    $presented = $this->presentOrder($order);
                    foreach (array_keys($totals) as $key) {
                        $totals[$key] += $presented[$key];
                    }
                }
            });

        $orders->through(function (Order $order): array {
            return $this->presentOrder($order);
        });

        return response()->json([
            'success' => true,
            'message' => 'Seller settlement estimates retrieved successfully.',
            'data' => $orders,
            'totals' => $totals,
            'currency' => 'IDR',
            'amount_unit' => 'whole_idr',
            'settlement_note' => 'These are pricing estimates, not payout records. Seller settlement remains subject to order completion and platform payout processing.',
        ]);
    }

    public function updateCosts(
        VendorOrderProfitCostRequest $request,
        int $order
    ): JsonResponse {
        $orderModel = Order::query()->findOrFail($order);
        abort_unless(
            $this->orderAccessService->canAccessStore(
                $request->user(),
                (int) $orderModel->store_id
            ),
            404
        );

        $costs = DB::transaction(function () use ($request, $orderModel): VendorOrderProfitCost {
            Order::query()->lockForUpdate()->findOrFail($orderModel->id);

            return VendorOrderProfitCost::query()->updateOrCreate(
                ['order_id' => $orderModel->id],
                [
                    ...$request->validated(),
                    'store_id' => $orderModel->store_id,
                    'updated_by' => $request->user()->id,
                ]
            );
        });

        return response()->json([
            'success' => true,
            'message' => 'Seller order costs saved successfully.',
            'data' => [
                'order_id' => $orderModel->id,
                'cogs_idr' => $costs->cogs_idr,
                'packing_idr' => $costs->packing_idr,
                'advertising_idr' => $costs->advertising_idr,
            ],
        ]);
    }

    private function ordersQuery(VendorProfitAnalyticsRequest $request, array $filters)
    {
        $storeIds = $this->orderAccessService->accessibleStoreIds($request->user());

        if (isset($filters['store_id'])) {
            abort_unless(
                $this->orderAccessService->canAccessStore(
                    $request->user(),
                    (int) $filters['store_id']
                ),
                404
            );
        }

        return Order::query()
            ->when(
                $storeIds !== null,
                fn ($query) => $query->whereIn('store_id', $storeIds)
            )
            ->when(
                isset($filters['store_id']),
                fn ($query) => $query->where('store_id', $filters['store_id'])
            )
            ->when(
                isset($filters['from_date']),
                fn ($query) => $query->whereDate('created_at', '>=', $filters['from_date'])
            )
            ->when(
                isset($filters['to_date']),
                fn ($query) => $query->whereDate('created_at', '<=', $filters['to_date'])
            );
    }

    private function presentOrder(Order $order): array
    {
        $costs = $order->profitCosts;
        $cogs = (int) ($costs?->cogs_idr ?? 0);
        $packing = (int) ($costs?->packing_idr ?? 0);
        $advertising = (int) ($costs?->advertising_idr ?? 0);
        $pricing = $order->pricing_snapshot ?? [];
        $sellerPricing = $pricing['seller'] ?? [];
        $settlementMinor = $sellerPricing['settlement_minor'] ?? null;
        $settlementIdr = $settlementMinor === null
            ? 0
            : $this->minorToWholeIdr((int) $settlementMinor);

        return [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'store_id' => $order->store_id,
            'store_name' => $order->store_name,
            'status' => $order->status->value,
            'created_at' => $order->created_at,
            'commission_idr' => isset($sellerPricing['commission_minor'])
                ? $this->minorToWholeIdr((int) $sellerPricing['commission_minor'])
                : 0,
            'service_fee_idr' => isset($sellerPricing['service_fee_minor'])
                ? $this->minorToWholeIdr((int) $sellerPricing['service_fee_minor'])
                : 0,
            'fixed_fee_idr' => isset($sellerPricing['fixed_fee_minor'])
                ? $this->minorToWholeIdr((int) $sellerPricing['fixed_fee_minor'])
                : 0,
            'seller_funded_discount_idr' => isset($sellerPricing['seller_funded_discount_minor'])
                ? $this->minorToWholeIdr((int) $sellerPricing['seller_funded_discount_minor'])
                : 0,
            'platform_funded_discount_idr' => isset($pricing['voucher']['platform_funded_minor'])
                ? $this->minorToWholeIdr((int) $pricing['voucher']['platform_funded_minor'])
                : 0,
            'estimated_settlement_idr' => $settlementIdr,
            'cogs_idr' => $cogs,
            'packing_idr' => $packing,
            'advertising_idr' => $advertising,
            'estimated_profit_idr' => $settlementIdr - $cogs - $packing - $advertising,
            'profit_status' => $settlementMinor === null
                ? 'not_calculated'
                : 'estimated',
            'settlement_status' => $sellerPricing['settlement_status'] ?? 'not_calculated',
        ];
    }

    private function minorToWholeIdr(int $minor): int
    {
        $whole = intdiv($minor, 100);
        $remainder = $minor % 100;

        return $whole + ($remainder >= 50 ? 1 : 0);
    }
}
