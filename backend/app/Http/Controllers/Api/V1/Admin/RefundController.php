<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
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

    /**
     * Mark refund as processing.
     */
    public function processing(
        Request $request,
        PaymentRefund $refund
    ): JsonResponse {
        $validated = $request->validate([
            'provider_refund_id' => [
                'nullable',
                'string',
                'max:255',
            ],
            'response_payload' => [
                'nullable',
                'array',
            ],
        ]);

        $refund = $this->refundService->processProcessingRefund(
            $refund,
            $validated['provider_refund_id'] ?? null,
            $validated['response_payload'] ?? []
        );

        return response()->json([
            'message' => 'Refund marked as processing successfully.',
            'data' => $refund,
        ]);
    }

    /**
     * Mark refund as successful.
     */
    public function success(
        Request $request,
        PaymentRefund $refund
    ): JsonResponse {
        $validated = $request->validate([
            'provider_refund_id' => [
                'nullable',
                'string',
                'max:255',
            ],
            'response_payload' => [
                'nullable',
                'array',
            ],
        ]);

        $refund = $this->refundService->processSuccessfulRefund(
            $refund,
            $validated['provider_refund_id'] ?? null,
            $validated['response_payload'] ?? []
        );

        return response()->json([
            'message' => 'Refund processed successfully.',
            'data' => $refund,
        ]);
    }

    /**
     * Mark refund as failed.
     */
    public function failed(
        Request $request,
        PaymentRefund $refund
    ): JsonResponse {
        $validated = $request->validate([
            'provider_refund_id' => [
                'nullable',
                'string',
                'max:255',
            ],
            'response_payload' => [
                'nullable',
                'array',
            ],
        ]);

        $refund = $this->refundService->processFailedRefund(
            $refund,
            $validated['provider_refund_id'] ?? null,
            $validated['response_payload'] ?? []
        );

        return response()->json([
            'message' => 'Refund marked as failed.',
            'data' => $refund,
        ]);
    }

    /**
     * Cancel a refund request.
     */
    public function cancel(
        Request $request,
        PaymentRefund $refund
    ): JsonResponse {
        $validated = $request->validate([
            'response_payload' => [
                'nullable',
                'array',
            ],
        ]);

        $refund = $this->refundService->processCancelledRefund(
            $refund,
            $validated['response_payload'] ?? []
        );

        return response()->json([
            'message' => 'Refund cancelled successfully.',
            'data' => $refund,
        ]);
    }
}
