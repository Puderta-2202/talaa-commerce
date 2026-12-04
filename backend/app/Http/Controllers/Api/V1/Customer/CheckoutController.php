<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Controllers\Controller;
use App\Http\Requests\CheckoutPreviewRequest;
use App\Modules\Checkout\Services\CheckoutService;
use Illuminate\Http\JsonResponse;

class CheckoutController extends Controller
{
    public function __construct(
        protected CheckoutService $checkoutService
    ) {}

    public function preview(CheckoutPreviewRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data = $this->checkoutService->preview(
            (int) $request->user()->id,
            isset($data['address_id']) ? (int) $data['address_id'] : null,
            $data['shipping_method_ids'] ?? [],
            $data['voucher_code'] ?? null
        );

        return response()->json([
            'success' => true,
            'message' => 'Checkout preview generated successfully.',
            'data' => $data,
        ]);
    }
}
