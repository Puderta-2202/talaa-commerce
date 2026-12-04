<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\InitiatePaymentRequest;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Modules\Payment\Services\PaymentLifecycleService;
use App\Modules\Payment\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PaymentController extends Controller
{
    public function __construct(
        protected PaymentService $paymentService
    ) {}

    /**
     * Get authenticated user's payment history.
     */
    public function index(Request $request): JsonResponse
    {
        $payments = Payment::query()
            ->where(function ($query) use ($request) {
                $query->whereHas('orderGroup', function ($orderGroupQuery) use ($request) {
                    $orderGroupQuery->where(
                        'user_id',
                        $request->user()->id
                    );
                })
                    ->orWhereHas('order.orderGroup', function ($orderGroupQuery) use ($request) {
                        $orderGroupQuery->where(
                            'user_id',
                            $request->user()->id
                        );
                    });
            })
            ->with([
                'paymentMethod:id,code,name,type',
                'orderGroup:id,order_group_number,grand_total',
                'order:id,order_number,grand_total,order_group_id',
            ])
            ->latest()
            ->paginate(15);

        return response()->json($payments);
    }

    /**
     * Create payment for an order group.
     */
    public function store(
        InitiatePaymentRequest $request,
        OrderGroup $orderGroup,
        PaymentLifecycleService $lifecycle
    ): JsonResponse {
        abort_unless(
            $orderGroup->user_id === $request->user()->id,
            404
        );

        $idempotencyKey = trim((string) $request->header('Idempotency-Key'));
        abort_if($idempotencyKey === '' || strlen($idempotencyKey) > 150, 400, 'A valid Idempotency-Key header is required.');

        $result = $lifecycle->initiate(
            (int) $request->user()->id,
            (int) $orderGroup->id,
            (int) $request->validated('payment_method_id'),
            $idempotencyKey
        );

        return response()->json([
            'message' => 'Payment initiation accepted; final status awaits a verified provider event.',
            'data' => [
                'payment' => [
                    'id' => $result['payment']->id,
                    'payment_number' => $result['payment']->payment_number,
                    'amount' => $result['payment']->amount,
                    'currency' => $result['payment']->currency,
                    'status' => $result['payment']->status,
                    'expires_at' => $result['payment']->expires_at,
                ],
                'transaction' => [
                    'id' => $result['transaction']->id,
                    'transaction_number' => $result['transaction']->transaction_number,
                    'status' => $result['transaction']->status,
                ],
                'provider_data' => $result['public_data'] ?? [],
                'idempotent_replay' => $result['replayed'],
            ],
        ], $result['replayed'] ? 200 : 201);
    }

    /**
     * Create Cash on Delivery payment for an order.
     */
    public function storeCod(
        Request $request,
        Order $order
    ): JsonResponse {
        // Ensure the order belongs to the authenticated customer.
        abort_unless(
            $order->orderGroup?->user_id === $request->user()->id,
            404
        );

        $paymentMethod = PaymentMethod::where('code', 'cod')
            ->where('is_active', true)
            ->firstOrFail();

        $payment = DB::transaction(function () use (
            $order,
            $paymentMethod
        ) {
            return $this->paymentService->createCodPayment(
                $order,
                $paymentMethod
            );
        });

        return response()->json([
            'message' => 'COD payment created successfully.',
            'data' => [
                'id' => $payment->id,
                'payment_number' => $payment->payment_number,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'status' => $payment->status,
                'payment_method' => [
                    'id' => $paymentMethod->id,
                    'code' => $paymentMethod->code,
                    'name' => $paymentMethod->name,
                    'type' => $paymentMethod->type,
                ],
                'order' => [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'grand_total' => $order->grand_total,
                    'payment_status' => $order->fresh()->payment_status,
                ],
                'created_at' => $payment->created_at,
            ],
        ], 201);
    }

    /**
     * Display payment details.
     */
    public function show(
        Request $request,
        Payment $payment
    ): JsonResponse {
        $payment->loadMissing(['orderGroup', 'order']);

        $belongsToUser =
            $payment->orderGroup?->user_id === $request->user()->id
            || $payment->order?->orderGroup?->user_id === $request->user()->id;

        abort_unless($belongsToUser, 404);

        $payment->load([
            'paymentMethod:id,code,name,type',
            'orderGroup:id,order_group_number,grand_total,payment_status,status',
            'order:id,order_number,grand_total,status,payment_status',
            'transactions',
            'refunds',
        ]);

        return response()->json([
            'data' => [
                'id' => $payment->id,
                'payment_number' => $payment->payment_number,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'status' => $payment->status,
                'payment_reference' => $payment->payment_reference,
                'expires_at' => $payment->expires_at,
                'paid_at' => $payment->paid_at,
                'created_at' => $payment->created_at,

                'payment_method' => $payment->paymentMethod,

                'order_group' => $payment->orderGroup,
                'order' => $payment->order,

                'transactions' => $payment->transactions->map(
                    fn ($transaction) => [
                        'id' => $transaction->id,
                        'transaction_number' => $transaction->transaction_number,
                        'type' => $transaction->type,
                        'status' => $transaction->status,
                        'amount' => $transaction->amount,
                        'processed_at' => $transaction->processed_at,
                        'created_at' => $transaction->created_at,
                    ]
                ),

                'refunds' => $payment->refunds->map(
                    fn ($refund) => [
                        'id' => $refund->id,
                        'refund_number' => $refund->refund_number,
                        'amount' => $refund->amount,
                        'status' => $refund->status,
                        'reason' => $refund->reason,
                        'processed_at' => $refund->processed_at,
                        'created_at' => $refund->created_at,
                    ]
                ),
            ],
        ]);
    }

    public function cancel(
        Request $request,
        Payment $payment,
        PaymentLifecycleService $lifecycle
    ): JsonResponse {
        $result = $lifecycle->requestCancellation(
            (int) $request->user()->id,
            (int) $payment->id
        );

        return response()->json([
            'message' => 'Cancellation requested; payment status changes only after a verified provider event.',
            'data' => [
                'payment_id' => $result['payment']->id,
                'status' => $result['payment']->status,
                'cancellation_status' => $result['cancellation_status'],
            ],
        ], 202);
    }
}
