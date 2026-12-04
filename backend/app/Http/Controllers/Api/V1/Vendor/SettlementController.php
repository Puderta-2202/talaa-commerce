<?php

namespace App\Http\Controllers\Api\V1\Vendor;

use App\Http\Controllers\Controller;
use App\Http\Requests\StorePayoutRequest;
use App\Models\SellerPayout;
use App\Models\Store;
use App\Modules\Order\Services\OrderAccessService;
use App\Modules\Settlement\Services\PayoutService;
use App\Modules\Settlement\Services\SettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class SettlementController extends Controller
{
    public function __construct(
        private readonly OrderAccessService $orderAccess,
        private readonly SettlementService $settlements,
        private readonly PayoutService $payouts
    ) {}

    public function settlements(Request $request): JsonResponse
    {
        $storeIds = $this->orderAccess->accessibleStoreIds($request->user());
        $storeId = $this->singleStoreFilter($request, $storeIds);
        $query = $this->settlements->ledgerQuery($storeId)
            ->where('entry_type', 'settlement_release');
        if ($storeIds !== null && $storeId === null) {
            $query->whereIn('store_id', $storeIds);
        }
        $entries = $query->paginate(25);

        return response()->json($entries);
    }

    public function ledger(Request $request): JsonResponse
    {
        $storeIds = $this->orderAccess->accessibleStoreIds($request->user());
        $storeId = $this->singleStoreFilter($request, $storeIds);
        $query = $this->settlements->ledgerQuery($storeId);
        if ($storeIds !== null && $storeId === null) {
            $query->whereIn('store_id', $storeIds);
        }

        return response()->json($query->paginate(50));
    }

    public function balance(Request $request): JsonResponse
    {
        $storeIds = $this->orderAccess->accessibleStoreIds($request->user());
        $storeId = $this->singleStoreFilter($request, $storeIds);
        $ids = $storeId !== null
            ? collect([$storeId])
            : ($storeIds ?? Store::query()->pluck('id'));

        return response()->json([
            'data' => $ids->map(fn (int $id): array => [
                'store_id' => $id,
                ...$this->settlements->balance($id),
            ])->values(),
        ]);
    }

    public function requestPayout(StorePayoutRequest $request): JsonResponse
    {
        $storeId = (int) $request->validated('store_id');
        abort_unless($this->orderAccess->canAccessStore($request->user(), $storeId), 404);
        $key = trim((string) $request->header('Idempotency-Key'));
        abort_if($key === '' || strlen($key) > 150, 400, 'A valid Idempotency-Key header is required.');

        $result = $this->payouts->request(
            $request->user(),
            $request->validated(),
            $key
        );

        return response()->json([
            'data' => $this->payouts->present($result['payout']),
            'idempotent_replay' => $result['replayed'],
        ], $result['replayed'] ? 200 : 201);
    }

    public function payouts(Request $request): JsonResponse
    {
        $storeIds = $this->orderAccess->accessibleStoreIds($request->user());
        $payouts = SellerPayout::query()
            ->when($storeIds !== null, fn ($query) => $query->whereIn('store_id', $storeIds))
            ->when($request->filled('store_id'), function ($query) use ($request): void {
                $storeId = (int) $request->input('store_id');
                abort_unless($this->orderAccess->canAccessStore($request->user(), $storeId), 404);
                $query->where('store_id', $storeId);
            })
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->input('status')))
            ->latest()
            ->paginate(25);
        $payouts->through(fn (SellerPayout $payout): array => $this->payouts->present($payout));

        return response()->json($payouts);
    }

    public function showPayout(Request $request, SellerPayout $payout): JsonResponse
    {
        abort_unless(
            $this->orderAccess->canAccessStore($request->user(), (int) $payout->store_id),
            404
        );

        return response()->json([
            'data' => $this->payouts->present($payout->load('events')),
        ]);
    }

    public function cancelPayout(Request $request, SellerPayout $payout): JsonResponse
    {
        abort_unless(
            $this->orderAccess->canAccessStore($request->user(), (int) $payout->store_id),
            404
        );

        return response()->json([
            'data' => $this->payouts->present(
                $this->payouts->cancel($payout, $request->user())->load('events')
            ),
        ]);
    }

    private function singleStoreFilter(Request $request, ?Collection $storeIds): ?int
    {
        if (! $request->filled('store_id')) {
            return null;
        }

        $storeId = (int) $request->input('store_id');
        abort_unless($this->orderAccess->canAccessStore($request->user(), $storeId), 404);

        return $storeId;
    }
}
