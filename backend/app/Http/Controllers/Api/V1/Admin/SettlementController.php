<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\CompletePayoutRequest;
use App\Http\Requests\FailPayoutRequest;
use App\Http\Requests\ManualLedgerAdjustmentRequest;
use App\Http\Requests\ProcessPayoutRequest;
use App\Http\Requests\RejectPayoutRequest;
use App\Http\Requests\UpdateSettlementPolicyRequest;
use App\Models\SellerPayout;
use App\Models\SettlementHold;
use App\Modules\Settlement\Services\PayoutService;
use App\Modules\Settlement\Services\SettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettlementController extends Controller
{
    public function __construct(
        private readonly SettlementService $settlements,
        private readonly PayoutService $payouts
    ) {}

    public function settlements(Request $request): JsonResponse
    {
        $entries = $this->settlements->ledgerQuery($this->storeFilter($request))
            ->where('entry_type', 'settlement_release')
            ->paginate(50);

        return response()->json($entries);
    }

    public function ledger(Request $request): JsonResponse
    {
        return response()->json(
            $this->settlements->ledgerQuery($this->storeFilter($request))->paginate(50)
        );
    }

    public function holds(Request $request): JsonResponse
    {
        $holds = SettlementHold::query()
            ->with([
                'store:id,name',
                'order:id,order_number',
                'customerReturn:id,reference,status',
                'dispute:id,reference,status,payment_refund_id',
                'events',
            ])
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->input('status')))
            ->when($request->boolean('payout_at_risk'), fn ($query) => $query->where('payout_at_risk', true))
            ->latest()
            ->paginate(25);

        return response()->json($holds);
    }

    public function policy(): JsonResponse
    {
        return response()->json(['data' => $this->settlements->policy()]);
    }

    public function updatePolicy(UpdateSettlementPolicyRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->settlements->updatePolicy($request->validated()),
        ]);
    }

    public function adjustLedger(ManualLedgerAdjustmentRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->settlements->manualAdjustment(
                $request->user(),
                $request->validated()
            ),
        ], 201);
    }

    public function payouts(Request $request): JsonResponse
    {
        $payouts = SellerPayout::query()
            ->with('store:id,name')
            ->when($request->filled('store_id'), fn ($query) => $query->where('store_id', $request->integer('store_id')))
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->input('status')))
            ->latest()
            ->paginate(25);
        $payouts->through(fn (SellerPayout $payout): array => [
            ...$this->payouts->present($payout),
            'store' => $payout->store,
        ]);

        return response()->json($payouts);
    }

    public function showPayout(SellerPayout $payout): JsonResponse
    {
        $payout->load(['store:id,name', 'events']);

        return response()->json([
            'data' => [
                ...$this->payouts->present($payout),
                'store' => $payout->store,
            ],
        ]);
    }

    public function approvePayout(Request $request, SellerPayout $payout): JsonResponse
    {
        return $this->payoutResponse($this->payouts->approve($payout, $request->user()));
    }

    public function rejectPayout(
        RejectPayoutRequest $request,
        SellerPayout $payout
    ): JsonResponse {
        return $this->payoutResponse(
            $this->payouts->reject($payout, $request->user(), $request->validated('reason'))
        );
    }

    public function processPayout(
        ProcessPayoutRequest $request,
        SellerPayout $payout
    ): JsonResponse {
        return $this->payoutResponse(
            $this->payouts->process(
                $payout,
                $request->user(),
                $request->validated('transfer_reference')
            )
        );
    }

    public function completePayout(
        CompletePayoutRequest $request,
        SellerPayout $payout
    ): JsonResponse {
        return $this->payoutResponse(
            $this->payouts->complete(
                $payout,
                $request->user(),
                $request->validated('evidence_reference')
            )
        );
    }

    public function failPayout(
        FailPayoutRequest $request,
        SellerPayout $payout
    ): JsonResponse {
        return $this->payoutResponse(
            $this->payouts->fail($payout, $request->user(), $request->validated('reason'))
        );
    }

    private function payoutResponse(SellerPayout $payout): JsonResponse
    {
        return response()->json([
            'data' => $this->payouts->present($payout->load(['store:id,name', 'events'])),
        ]);
    }

    private function storeFilter(Request $request): ?int
    {
        return $request->filled('store_id') ? $request->integer('store_id') : null;
    }
}
