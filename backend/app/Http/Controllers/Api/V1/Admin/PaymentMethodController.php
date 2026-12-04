<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StorePaymentMethodRequest;
use App\Http\Requests\UpdatePaymentMethodRequest;
use App\Models\PaymentMethod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PaymentMethodController extends Controller
{
    /**
     * Display a listing of payment methods.
     */
    public function index(Request $request): JsonResponse
    {
        $query = PaymentMethod::query();

        if ($request->has('is_active')) {
            $query->where(
                'is_active',
                filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN)
            );
        }

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        if ($request->filled('search')) {
            $search = $request->search;

            $query->where(function ($q) use ($search) {
                $q->where('name', 'ILIKE', "%{$search}%")
                    ->orWhere('code', 'ILIKE', "%{$search}%");
            });
        }

        $paymentMethods = $query
            ->orderBy('sort_order')
            ->orderBy('name')
            ->paginate(15);

        $paymentMethods->getCollection()->transform(
            fn (PaymentMethod $method): array => $this->serializePaymentMethod($method)
        );

        return response()->json($paymentMethods);
    }

    /**
     * Store a newly created payment method.
     */
    public function store(
        StorePaymentMethodRequest $request
    ): JsonResponse {
        $paymentMethod = PaymentMethod::create(
            $request->validated()
        );

        return response()->json([
            'message' => 'Payment method created successfully.',
            'data' => $this->serializePaymentMethod($paymentMethod),
        ], 201);
    }

    /**
     * Display the specified payment method.
     */
    public function show(
        PaymentMethod $paymentMethod
    ): JsonResponse {
        return response()->json([
            'data' => $this->serializePaymentMethod($paymentMethod),
        ]);
    }

    /**
     * Update the specified payment method.
     */
    public function update(
        UpdatePaymentMethodRequest $request,
        PaymentMethod $paymentMethod
    ): JsonResponse {
        $paymentMethod->update($request->validated());

        return response()->json([
            'message' => 'Payment method updated successfully.',
            'data' => $this->serializePaymentMethod($paymentMethod->fresh()),
        ]);
    }

    /**
     * Remove the specified payment method.
     */
    public function destroy(
        PaymentMethod $paymentMethod
    ): JsonResponse {
        if ($paymentMethod->payments()->exists()) {
            throw ValidationException::withMessages([
                'payment_method' => 'Payment method cannot be deleted because it has existing payments. Deactivate it instead.',
            ]);
        }

        $paymentMethod->delete();

        return response()->json([
            'message' => 'Payment method deleted successfully.',
        ]);
    }

    private function serializePaymentMethod(PaymentMethod $method): array
    {
        return [
            'id' => $method->id,
            'code' => $method->code,
            'name' => $method->name,
            'type' => $method->type,
            'provider' => $method->provider,
            'instructions' => $method->instructions,
            'configuration' => $method->safePublicConfiguration(),
            'is_active' => $method->is_active,
            'sort_order' => $method->sort_order,
            'created_at' => $method->created_at,
            'updated_at' => $method->updated_at,
        ];
    }
}
