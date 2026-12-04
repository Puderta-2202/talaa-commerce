<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReturnPolicyOverrideRequest;
use App\Http\Requests\ReturnPolicyRequest;
use App\Http\Requests\StartReturnRefundRequest;
use App\Http\Requests\VendorReturnReviewRequest;
use App\Models\CustomerReturn;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\ReturnPolicyOverride;
use App\Modules\Payment\Services\PaymentLifecycleService;
use App\Modules\Payment\Services\PaymentRefundService;
use App\Modules\Returns\Services\ReturnService;
use App\Modules\Settlement\Services\SettlementService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReturnController extends Controller
{
    public function __construct(
        private readonly ReturnService $returns,
        private readonly SettlementService $settlements
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = CustomerReturn::query()
            ->with(['items.orderItem', 'evidence', 'events', 'order:id,order_number,payment_status,status']);
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('store_id')) {
            $query->where('store_id', $request->integer('store_id'));
        }

        return response()->json(['success' => true, 'data' => $query->latest()->paginate(20)]);
    }

    public function show(CustomerReturn $return): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $return->load([
                'items.orderItem',
                'evidence',
                'events',
                'paymentRefund:id,refund_number,amount,status,processed_at',
            ]),
        ]);
    }

    public function decision(
        VendorReturnReviewRequest $request,
        CustomerReturn $return
    ): JsonResponse {
        $data = $request->validated();
        $updated = $this->returns->review(
            $return,
            $request->user(),
            $data['decision'] === 'approve',
            $data['reason'] ?? null
        );

        return response()->json(['success' => true, 'data' => $updated]);
    }

    public function startRefund(
        StartReturnRefundRequest $request,
        CustomerReturn $return,
        PaymentRefundService $refunds,
        PaymentLifecycleService $lifecycle
    ): JsonResponse {
        $idempotencyKey = trim((string) $request->header('Idempotency-Key'));
        abort_if($idempotencyKey === '' || strlen($idempotencyKey) > 150, 400, 'A valid Idempotency-Key header is required.');
        $data = $request->validated();

        [$refund, $replayed] = DB::transaction(function () use (
            $return,
            $request,
            $refunds,
            $idempotencyKey,
            $data
        ): array {
            $lockedReturn = CustomerReturn::query()->lockForUpdate()->findOrFail($return->id);
            if ($lockedReturn->payment_refund_id !== null) {
                $existing = PaymentRefund::query()->findOrFail($lockedReturn->payment_refund_id);
                if ($existing->idempotency_key !== $idempotencyKey) {
                    abort(409, 'A refund has already been initiated for this return.');
                }
                $allocation = $existing->orderAllocations()
                    ->where('order_id', $lockedReturn->order_id)
                    ->first();
                if ($allocation === null
                    || (int) $allocation->seller_debit_minor !== (int) $data['seller_debit_minor']
                    || (int) $allocation->platform_funded_minor !== (int) $data['platform_funded_minor']) {
                    abort(409, 'This idempotency key was already used with different refund allocations.');
                }

                return [$existing, true];
            }
            $amountMinor = $this->returns->refundableAmountMinor($lockedReturn);
            if ($amountMinor <= 0
                || (int) $data['seller_debit_minor'] + (int) $data['platform_funded_minor'] > $amountMinor) {
                throw ValidationException::withMessages([
                    'allocations' => 'The funding allocation must be non-negative and no greater than the accepted item refund amount.',
                ]);
            }

            $order = $lockedReturn->order()->lockForUpdate()->firstOrFail();
            $payments = Payment::query()
                ->whereIn('status', ['paid', 'partially_refunded'])
                ->where(function (Builder $query) use ($order): void {
                    $query->where('order_group_id', $order->order_group_id)
                        ->orWhere('order_id', $order->id);
                })
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();
            $payment = $payments->first();
            if ($payment === null) {
                throw ValidationException::withMessages([
                    'payment' => 'No paid payment is available for this order return.',
                ]);
            }

            $refund = $refunds->createRefund(
                $payment,
                $this->minorToAmount($amountMinor),
                "Accepted return {$lockedReturn->reference}",
                $idempotencyKey
            );
            $this->settlements->recordRefundAllocations($refund, [[
                'order_id' => (int) $order->id,
                'refund_amount_minor' => $amountMinor,
                'seller_debit_minor' => (int) $data['seller_debit_minor'],
                'platform_funded_minor' => (int) $data['platform_funded_minor'],
            ]], (int) $request->user()->id);
            $this->returns->attachRefund($lockedReturn, (int) $refund->id, $request->user());

            return [$refund, false];
        });

        $result = $lifecycle->initiateRefund((int) $refund->id, $idempotencyKey);

        return response()->json([
            'success' => true,
            'message' => 'Return refund initiation submitted; final status awaits a verified provider event.',
            'data' => $this->presentRefund((int) $refund->id),
            'idempotent_replay' => $replayed || $result['replayed'],
        ], $replayed || $result['replayed'] ? 200 : 202);
    }

    public function policy(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->returns->policy()]);
    }

    public function updatePolicy(ReturnPolicyRequest $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->returns->updatePolicy($request->validated()),
        ]);
    }

    public function overrides(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => ReturnPolicyOverride::query()->with(['product:id,name', 'category:id,name'])->paginate(20),
        ]);
    }

    public function storeOverride(ReturnPolicyOverrideRequest $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->returns->saveOverride($request->validated(), $request->user()),
        ], 201);
    }

    public function deleteOverride(ReturnPolicyOverride $override): JsonResponse
    {
        $override->delete();

        return response()->json(['success' => true]);
    }

    private function minorToAmount(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    private function presentRefund(int $refundId): array
    {
        $refund = PaymentRefund::query()->with('orderAllocations')->findOrFail($refundId);

        return [
            'id' => $refund->id,
            'refund_number' => $refund->refund_number,
            'amount' => $refund->amount,
            'status' => $refund->status->value,
            'processed_at' => $refund->processed_at,
            'allocations' => $refund->orderAllocations->map(fn ($allocation): array => [
                'order_id' => $allocation->order_id,
                'refund_amount_minor' => $allocation->refund_amount_minor,
                'seller_debit_minor' => $allocation->seller_debit_minor,
                'platform_funded_minor' => $allocation->platform_funded_minor,
                'other_refund_minor' => $allocation->other_refund_minor,
            ])->values(),
        ];
    }
}
