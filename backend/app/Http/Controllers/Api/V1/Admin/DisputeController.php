<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\AssignDisputeRequest;
use App\Http\Requests\DisputeMessageRequest;
use App\Http\Requests\ResolveDisputeRequest;
use App\Http\Requests\StartDisputeRefundRequest;
use App\Models\Dispute;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\User;
use App\Modules\Payment\Services\PaymentLifecycleService;
use App\Modules\Payment\Services\PaymentRefundService;
use App\Modules\Returns\Services\DisputeService;
use App\Modules\Settlement\Services\SettlementService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DisputeController extends Controller
{
    public function __construct(
        private readonly DisputeService $disputes,
        private readonly SettlementService $settlements
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = $this->disputes->accessibleDisputes($request->user(), 'admin');
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('store_id')) {
            $query->where('store_id', $request->integer('store_id'));
        }

        return response()->json(['success' => true, 'data' => $query->paginate(20)]);
    }

    public function show(Dispute $dispute): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $dispute->load([
                'order',
                'orderItem',
                'customerReturn',
                'evidence',
                'messages.actor',
                'events',
                'paymentRefund:id,refund_number,amount,status,processed_at',
            ]),
        ]);
    }

    public function assign(AssignDisputeRequest $request, Dispute $dispute): JsonResponse
    {
        $assigneeId = $request->validated('assigned_admin_id');
        $assignee = $assigneeId === null ? null : User::query()->findOrFail($assigneeId);
        $updated = $this->disputes->assign($dispute, $request->user(), $assignee);

        return response()->json(['success' => true, 'data' => $updated]);
    }

    public function respond(
        DisputeMessageRequest $request,
        Dispute $dispute
    ): JsonResponse {
        $data = $request->validated();
        $updated = $this->disputes->adminRespond(
            $dispute,
            $request->user(),
            $data['message'],
            $data['awaiting_party'] ?? null,
            (bool) ($data['is_internal'] ?? false)
        );

        return response()->json(['success' => true, 'data' => $updated]);
    }

    public function resolve(ResolveDisputeRequest $request, Dispute $dispute): JsonResponse
    {
        $data = $request->validated();
        $updated = $this->disputes->resolve(
            $dispute,
            $request->user(),
            $data['outcome'],
            $data['reason'],
            (bool) $data['refund_recommended']
        );

        return response()->json(['success' => true, 'data' => $updated]);
    }

    public function startRefund(
        StartDisputeRefundRequest $request,
        Dispute $dispute,
        PaymentRefundService $refunds,
        PaymentLifecycleService $lifecycle
    ): JsonResponse {
        $idempotencyKey = trim((string) $request->header('Idempotency-Key'));
        abort_if($idempotencyKey === '' || strlen($idempotencyKey) > 150, 400, 'A valid Idempotency-Key header is required.');
        $data = $request->validated();
        $amountMinor = (int) $data['amount_minor'];
        $sellerDebitMinor = (int) $data['seller_debit_minor'];
        $platformFundedMinor = (int) $data['platform_funded_minor'];
        if ($sellerDebitMinor + $platformFundedMinor > $amountMinor) {
            throw ValidationException::withMessages([
                'allocations' => 'Seller-funded and platform-funded portions cannot exceed the refund amount.',
            ]);
        }

        [$refund, $replayed] = DB::transaction(function () use (
            $dispute,
            $request,
            $refunds,
            $idempotencyKey,
            $amountMinor,
            $sellerDebitMinor,
            $platformFundedMinor
        ): array {
            $lockedDispute = Dispute::query()->lockForUpdate()->findOrFail($dispute->id);
            if ($lockedDispute->payment_refund_id !== null) {
                $existing = PaymentRefund::query()->findOrFail($lockedDispute->payment_refund_id);
                $allocation = $existing->orderAllocations()
                    ->where('order_id', $lockedDispute->order_id)
                    ->first();
                if ($existing->idempotency_key !== $idempotencyKey
                    || $allocation === null
                    || (int) $allocation->refund_amount_minor !== $amountMinor
                    || (int) $allocation->seller_debit_minor !== $sellerDebitMinor
                    || (int) $allocation->platform_funded_minor !== $platformFundedMinor) {
                    abort(409, 'This dispute already has a refund with different idempotency or allocation data.');
                }

                return [$existing, true];
            }
            if ($lockedDispute->status->value !== 'resolved' || ! $lockedDispute->refund_recommended) {
                abort(409, 'Only a resolved dispute with a refund recommendation can start a refund.');
            }

            $order = $lockedDispute->order()->lockForUpdate()->firstOrFail();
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
                    'payment' => 'No paid payment is available for this disputed order.',
                ]);
            }

            $refund = $refunds->createRefund(
                $payment,
                $this->minorToAmount($amountMinor),
                "Resolved dispute {$lockedDispute->reference}",
                $idempotencyKey
            );
            $this->settlements->recordRefundAllocations($refund, [[
                'order_id' => (int) $order->id,
                'refund_amount_minor' => $amountMinor,
                'seller_debit_minor' => $sellerDebitMinor,
                'platform_funded_minor' => $platformFundedMinor,
            ]], (int) $request->user()->id);
            $this->disputes->attachRefund($lockedDispute, (int) $refund->id, $request->user());

            return [$refund, false];
        });

        $result = $lifecycle->initiateRefund((int) $refund->id, $idempotencyKey);

        return response()->json([
            'success' => true,
            'message' => 'Dispute refund initiation submitted; final status awaits a verified provider event.',
            'data' => $this->presentRefund((int) $refund->id),
            'idempotent_replay' => $replayed || $result['replayed'],
        ], $replayed || $result['replayed'] ? 200 : 202);
    }

    public function close(Request $request, Dispute $dispute): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:5000']]);

        return response()->json([
            'success' => true,
            'data' => $this->disputes->close($dispute, $request->user(), $data['reason']),
        ]);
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
