<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentReconciliation;
use App\Modules\Payment\Gateways\PaymentGatewayRegistry;
use App\Modules\Payment\Services\PaymentLifecycleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $payments = Payment::query()
            ->with(['paymentMethod:id,code,name,provider', 'orderGroup:id,order_group_number,user_id'])
            ->when($request->filled('status'), fn ($query) => $query->where('status', (string) $request->input('status')))
            ->when($request->filled('provider'), fn ($query) => $query->whereHas(
                'paymentMethod',
                fn ($methodQuery) => $methodQuery->where('provider', (string) $request->input('provider'))
            ))
            ->latest()
            ->paginate(25);

        return response()->json($payments);
    }

    public function show(Payment $payment): JsonResponse
    {
        return response()->json([
            'data' => $payment->load([
                'paymentMethod:id,code,name,provider',
                'orderGroup:id,order_group_number,payment_status',
                'transactions:id,payment_id,transaction_number,provider_transaction_id,type,status,amount,processed_at,created_at',
                'refunds:id,payment_id,refund_number,provider_refund_id,amount,reason,status,processed_at,created_at',
            ]),
        ]);
    }

    public function events(Request $request): JsonResponse
    {
        $events = PaymentEvent::query()
            ->when($request->filled('status'), fn ($query) => $query->where('processing_status', (string) $request->input('status')))
            ->when($request->filled('provider'), fn ($query) => $query->where('provider', (string) $request->input('provider')))
            ->latest()
            ->paginate(25);

        return response()->json($events);
    }

    public function reconciliations(Request $request): JsonResponse
    {
        return response()->json(
            PaymentReconciliation::query()
                ->with('payment:id,payment_number,status')
                ->when($request->filled('outcome'), fn ($query) => $query->where('outcome', (string) $request->input('outcome')))
                ->latest('checked_at')
                ->paginate(25)
        );
    }

    public function reconciliationCandidates(): JsonResponse
    {
        return response()->json([
            'data' => Payment::query()
                ->with(['paymentMethod:id,code,name,provider', 'orderGroup:id,order_group_number'])
                ->whereIn('status', ['pending', 'processing'])
                ->whereNotExists(function ($query): void {
                    $query->selectRaw('1')
                        ->from('payment_events')
                        ->whereColumn('payment_events.payment_id', 'payments.id')
                        ->where('payment_events.processing_status', 'processed')
                        ->whereNotNull('payment_events.event_id');
                })
                ->orderBy('created_at')
                ->limit(100)
                ->get(),
        ]);
    }

    public function reconcile(
        Payment $payment,
        PaymentGatewayRegistry $gateways,
        PaymentLifecycleService $lifecycle
    ): JsonResponse {
        $payment->loadMissing('paymentMethod');
        $adapter = $gateways->forProvider($payment->paymentMethod->provider);
        $transaction = $payment->transactions()
            ->whereIn('type', ['payment', 'cod_collection'])
            ->latest('id')
            ->firstOrFail();
        $providerResult = $adapter->checkPaymentStatus($transaction);
        $reconciliation = $lifecycle->recordReconciliation($payment, $providerResult);

        return response()->json(['data' => $reconciliation], 201);
    }
}
