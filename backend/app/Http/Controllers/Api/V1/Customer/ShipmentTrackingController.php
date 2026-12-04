<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Controllers\Controller;
use App\Modules\Shipping\Services\ShipmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShipmentTrackingController extends Controller
{
    public function __construct(
        private readonly ShipmentService $shipmentService
    ) {}

    public function show(Request $request, int $order): JsonResponse
    {
        $shipment = $this->shipmentService->customerShipment(
            (int) $request->user()->id,
            $order
        );

        return response()->json([
            'success' => true,
            'data' => [
                'order_id' => $shipment->order_id,
                'shipping_method' => $shipment->shipping_method_name,
                'carrier_name' => $shipment->carrier_name,
                'tracking_number' => $shipment->tracking_number,
                'status' => $shipment->status,
                'estimate_min_days' => $shipment->estimate_min_days,
                'estimate_max_days' => $shipment->estimate_max_days,
                'events' => $shipment->events->map(fn ($event): array => [
                    'status' => $event->status,
                    'description' => $event->description,
                    'location' => $event->location,
                    'occurred_at' => $event->occurred_at,
                ])->values(),
            ],
        ]);
    }
}
