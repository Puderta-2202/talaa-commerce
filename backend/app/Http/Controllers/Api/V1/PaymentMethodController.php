<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PaymentMethod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentMethodController extends Controller
{
    /**
     * Display active payment methods.
     */
    public function index(Request $request): JsonResponse
    {
        $query = PaymentMethod::query()
            ->where('is_active', true);

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        $paymentMethods = $query
            ->orderBy('sort_order')
            ->orderBy('name')
            ->paginate(15);

        return response()->json([
            'data' => $paymentMethods->getCollection()
                ->map(fn (PaymentMethod $method) => [
                    'id' => $method->id,
                    'code' => $method->code,
                    'name' => $method->name,
                    'type' => $method->type,
                    'provider' => $method->provider,
                    'instructions' => $method->instructions,
                    'configuration' => $method->safePublicConfiguration(),
                ]),
            'meta' => [
                'current_page' => $paymentMethods->currentPage(),
                'last_page' => $paymentMethods->lastPage(),
                'per_page' => $paymentMethods->perPage(),
                'total' => $paymentMethods->total(),
            ],
        ]);
    }

    /**
     * Display a specific active payment method.
     */
    public function show(PaymentMethod $paymentMethod): JsonResponse
    {
        if (! $paymentMethod->is_active) {
            return response()->json([
                'message' => 'Payment method is unavailable.',
            ], 404);
        }

        return response()->json([
            'data' => [
                'id' => $paymentMethod->id,
                'code' => $paymentMethod->code,
                'name' => $paymentMethod->name,
                'type' => $paymentMethod->type,
                'provider' => $paymentMethod->provider,
                'instructions' => $paymentMethod->instructions,
                'configuration' => $paymentMethod->safePublicConfiguration(),
            ],
        ]);
    }
}
