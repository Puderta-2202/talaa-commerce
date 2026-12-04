<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\InitiateRefundRequest;
use App\Models\PaymentRefund;
use App\Modules\Payment\Services\PaymentLifecycleService;
use App\Modules\Settlement\Services\SettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RefundController extends Controller
{
    public function initiate(
        InitiateRefundRequest $request,
        PaymentRefund $refund,
        SettlementService $settlements,
        PaymentLifecycleService $lifecycle
    ): JsonResponse {
        $idempotencyKey = trim((string) $request->header('Idempotency-Key'));
        abort_if($idempotencyKey === '' || strlen($idempotencyKey) > 150, 400, 'A valid Idempotency-Key header is required.');

        $settlements->recordRefundAllocations(
            $refund,
            $request->validated('allocations'),
            (int) $request->user()->id
        );
        $result = $lifecycle->initiateRefund((int) $refund->id, $idempotencyKey);

        return response()->json([
            'message' => 'Refund initiation submitted; final status awaits a verified provider event.',
            'data' => $result['refund']->load('orderAllocations'),
            'idempotent_replay' => $result['replayed'],
        ], $result['replayed'] ? 200 : 202);
    }

    /**
     * Display all refund requests.
     */
    public function index(Request $request): JsonResponse
    {
        $query = PaymentRefund::query()
            ->with([
                'payment:id,payment_number,amount,currency,status',
                'paymentTransaction:id,transaction_number,type,status',
            ]);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $search = $request->search;

            $query->where(function ($q) use ($search) {
                $q->where('refund_number', 'ILIKE', "%{$search}%")
                    ->orWhere('provider_refund_id', 'ILIKE', "%{$search}%");
            });
        }

        $refunds = $query
            ->latest()
            ->paginate(15);

        return response()->json($refunds);
    }

    /**
     * Display refund details.
     */
    public function show(PaymentRefund $refund): JsonResponse
    {
        $refund->load([
            'payment:id,payment_number,amount,currency,status',
            'paymentTransaction:id,transaction_number,type,status,amount',
        ]);

        return response()->json([
            'data' => $refund,
        ]);
    }
}
