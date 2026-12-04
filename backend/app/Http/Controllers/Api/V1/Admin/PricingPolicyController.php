<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StorePricingPolicyRequest;
use App\Http\Requests\UpdatePricingPolicyRequest;
use App\Models\PricingPolicy;
use App\Modules\Checkout\Services\PricingPolicyService;
use Illuminate\Http\JsonResponse;

class PricingPolicyController extends Controller
{
    public function __construct(
        private readonly PricingPolicyService $pricingPolicyService
    ) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->pricingPolicyService->list(),
        ]);
    }

    public function store(StorePricingPolicyRequest $request): JsonResponse
    {
        $policy = $this->pricingPolicyService->create($request->validated());

        return response()->json([
            'success' => true,
            'message' => 'Pricing policy created successfully.',
            'data' => $policy->load(['store:id,name', 'category:id,name']),
        ], 201);
    }

    public function update(
        UpdatePricingPolicyRequest $request,
        PricingPolicy $pricingPolicy
    ): JsonResponse {
        return response()->json([
            'success' => true,
            'message' => 'Pricing policy updated successfully.',
            'data' => $this->pricingPolicyService->update(
                $pricingPolicy,
                $request->validated()
            ),
        ]);
    }

    public function destroy(PricingPolicy $pricingPolicy): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Pricing policy deactivated successfully.',
            'data' => $this->pricingPolicyService->deactivate($pricingPolicy),
        ]);
    }
}
