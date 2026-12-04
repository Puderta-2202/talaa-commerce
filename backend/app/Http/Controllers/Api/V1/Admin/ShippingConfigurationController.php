<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ShippingMethodRequest;
use App\Http\Requests\ShippingRateRequest;
use App\Http\Requests\ShippingZoneRequest;
use App\Models\Shipment;
use App\Models\ShippingMethod;
use App\Models\ShippingRate;
use App\Models\ShippingZone;
use App\Modules\Shipping\Services\ShippingConfigurationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShippingConfigurationController extends Controller
{
    public function __construct(
        private readonly ShippingConfigurationService $configurationService
    ) {}

    public function methods(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->configurationService->methods(),
        ]);
    }

    public function storeMethod(ShippingMethodRequest $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->configurationService->createMethod($request->validated()),
        ], 201);
    }

    public function updateMethod(ShippingMethodRequest $request, ShippingMethod $shippingMethod): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->configurationService->updateMethod(
                $shippingMethod,
                $request->validated()
            ),
        ]);
    }

    public function deleteMethod(ShippingMethod $shippingMethod): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->configurationService->deactivateMethod($shippingMethod),
        ]);
    }

    public function zones(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->configurationService->zones(),
        ]);
    }

    public function storeZone(ShippingZoneRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['country_code'] = strtoupper($data['country_code']);

        return response()->json([
            'success' => true,
            'data' => $this->configurationService->createZone($data),
        ], 201);
    }

    public function updateZone(ShippingZoneRequest $request, ShippingZone $shippingZone): JsonResponse
    {
        $data = $request->validated();
        $data['country_code'] = strtoupper($data['country_code']);

        return response()->json([
            'success' => true,
            'data' => $this->configurationService->updateZone($shippingZone, $data),
        ]);
    }

    public function deleteZone(ShippingZone $shippingZone): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->configurationService->deactivateZone($shippingZone),
        ]);
    }

    public function rates(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->configurationService->rates(),
        ]);
    }

    public function storeRate(ShippingRateRequest $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->configurationService->createRate($request->validated()),
        ], 201);
    }

    public function updateRate(ShippingRateRequest $request, ShippingRate $shippingRate): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->configurationService->updateRate($shippingRate, $request->validated()),
        ]);
    }

    public function deleteRate(ShippingRate $shippingRate): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->configurationService->deactivateRate($shippingRate),
        ]);
    }

    public function shipments(Request $request): JsonResponse
    {
        $shipments = Shipment::query()
            ->with(['order:id,order_group_id,store_id,store_name,order_number,status,shipping_amount', 'events'])
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->query('status')))
            ->orderByDesc('created_at')
            ->paginate(min(max((int) $request->query('per_page', 20), 1), 100));

        return response()->json(['success' => true, 'data' => $shipments]);
    }
}
