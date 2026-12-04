<?php

namespace App\Http\Controllers\Api\V1\Vendor;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateShipmentRequest;
use App\Http\Requests\UpdateShipmentStatusRequest;
use App\Models\Shipment;
use App\Modules\Order\Services\OrderAccessService;
use App\Modules\Order\Services\OrderStatusService;
use App\Modules\Shipping\Services\ShipmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShipmentController extends Controller
{
    public function __construct(
        private readonly ShipmentService $shipmentService,
        private readonly OrderAccessService $orderAccessService,
        private readonly OrderStatusService $orderStatusService
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->shipmentService->vendorShipments(
                $request->user(),
                $this->orderAccessService,
                min(max((int) $request->query('per_page', 20), 1), 100)
            )->through(fn (Shipment $shipment): array => $this->present($shipment)),
        ]);
    }

    public function store(CreateShipmentRequest $request, int $order): JsonResponse
    {
        $shipment = $this->shipmentService->createForOrder(
            $request->user(),
            $order,
            $request->validated(),
            $this->orderAccessService
        );

        return response()->json([
            'success' => true,
            'data' => $this->present($shipment),
        ], 201);
    }

    public function update(
        UpdateShipmentStatusRequest $request,
        int $shipment
    ): JsonResponse {
        $updated = $this->shipmentService->updateStatus(
            $request->user(),
            $shipment,
            $request->validated(),
            $this->orderAccessService,
            $this->orderStatusService
        );

        return response()->json([
            'success' => true,
            'data' => $this->present($updated),
        ]);
    }

    private function present(Shipment $shipment): array
    {
        return [
            'id' => $shipment->id,
            'order' => $shipment->order ? [
                'id' => $shipment->order->id,
                'order_number' => $shipment->order->order_number,
                'status' => $shipment->order->status->value,
                'shipping_amount' => $shipment->order->shipping_amount,
                'store_id' => $shipment->order->store_id,
                'store_name' => $shipment->order->store_name,
            ] : null,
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
            'created_at' => $shipment->created_at,
            'updated_at' => $shipment->updated_at,
        ];
    }
}
