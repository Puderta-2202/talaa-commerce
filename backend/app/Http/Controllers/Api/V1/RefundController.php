<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreRefundRequest;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Modules\Payment\Services\PaymentRefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RefundController extends Controller
{
    public function __construct(
        protected PaymentRefundService $refundService
    ) {}

    /**
     * Get authenticated user's refund history.
     */
    public function index(Request $request): JsonResponse
    {
        $refunds = PaymentRefund::query()
            ->whereHas('payment', function ($query) use ($request) {
                $query->where(function ($paymentQuery) use ($request) {
                    $paymentQuery
                        ->whereHas('orderGroup', function ($groupQuery) use ($request) {
                            $groupQuery->where('user_id', $request->user()->id);
                        })
                        ->orWhereHas('order.orderGroup', function ($groupQuery) use ($request) {
                            $groupQuery->where('user_id', $request->user()->id);
                        });
                });
            })
            ->with([
                'payment:id,payment_number,amount,currency,status',
            ])
            ->latest()
            ->paginate(15);

        return response()->json($refunds);
    }

    /**
     * Create a refund request.
     */
    public function store(
        StoreRefundRequest $request,
        Payment $payment
    ): JsonResponse {
        $payment->loadMissing(['orderGroup', 'order.orderGroup']);

        $belongsToUser =
            $payment->orderGroup?->user_id === $request->user()->id
            || $payment->order?->orderGroup?->user_id === $request->user()->id;

        abort_unless($belongsToUser, 404);

        $validated = $request->validated();
        $idempotencyKey = trim((string) $request->header('Idempotency-Key'));
        abort_if($idempotencyKey === '' || strlen($idempotencyKey) > 150, 400, 'A valid Idempotency-Key header is required.');

        $refund = $this->refundService->createRefund(
            $payment,
            $validated['amount'],
            $validated['reason'] ?? null,
            $idempotencyKey
        );

        return response()->json([
            'message' => 'Refund request created successfully.',
            'data' => [
                'id' => $refund->id,
                'refund_number' => $refund->refund_number,
                'amount' => $refund->amount,
                'reason' => $refund->reason,
                'status' => $refund->status,
                'created_at' => $refund->created_at,
            ],
        ], 201);
    }

    /**
     * Display refund details.
     */
    public function show(
        Request $request,
        PaymentRefund $refund
    ): JsonResponse {
        $refund->loadMissing([
            'payment.orderGroup',
            'payment.order.orderGroup',
        ]);

        $payment = $refund->payment;

        $belongsToUser =
            $payment?->orderGroup?->user_id === $request->user()->id
            || $payment?->order?->orderGroup?->user_id === $request->user()->id;

        abort_unless($belongsToUser, 404);

        return response()->json([
            'data' => [
                'id' => $refund->id,
                'refund_number' => $refund->refund_number,
                'amount' => $refund->amount,
                'reason' => $refund->reason,
                'status' => $refund->status,
                'processed_at' => $refund->processed_at,
                'created_at' => $refund->created_at,
                'payment' => [
                    'id' => $payment->id,
                    'payment_number' => $payment->payment_number,
                    'amount' => $payment->amount,
                    'currency' => $payment->currency,
                    'status' => $payment->status,
                ],
            ],
        ]);
    }
}
