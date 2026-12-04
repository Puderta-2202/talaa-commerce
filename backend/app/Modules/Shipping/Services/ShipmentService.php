<?php

namespace App\Modules\Shipping\Services;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use App\Models\User;
use App\Modules\Order\Services\OrderAccessService;
use App\Modules\Order\Services\OrderStatusService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ShipmentService
{
    private const TRANSITIONS = [
        'pending' => ['ready_to_ship'],
        'ready_to_ship' => ['shipped', 'failed'],
        'shipped' => ['in_transit', 'delivered', 'failed'],
        'in_transit' => ['delivered', 'failed'],
        'delivered' => ['returned'],
        'failed' => ['ready_to_ship', 'returned'],
        'returned' => [],
    ];

    public function vendorShipments(
        User $user,
        OrderAccessService $accessService,
        int $perPage = 20
    ): LengthAwarePaginator {
        $storeIds = $accessService->accessibleStoreIds($user);

        return Shipment::query()
            ->whereHas('order', fn ($query) => $query->when(
                $storeIds !== null,
                fn ($orderQuery) => $orderQuery->whereIn('store_id', $storeIds)
            ))
            ->with(['order:id,order_group_id,store_id,store_name,order_number,status,shipping_amount', 'events'])
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    public function createForOrder(
        User $user,
        int $orderId,
        array $data,
        OrderAccessService $accessService
    ): Shipment {
        return DB::transaction(function () use ($user, $orderId, $data, $accessService): Shipment {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);

            if (! $accessService->canAccessStore($user, (int) $order->store_id)) {
                abort(404);
            }

            if ($order->status !== OrderStatus::PROCESSING) {
                throw ValidationException::withMessages([
                    'order' => 'A shipment can only be created after the order enters processing.',
                ]);
            }

            $shippingSnapshot = $order->pricing_snapshot['shipping'] ?? null;

            if (! is_array($shippingSnapshot) || ! isset($shippingSnapshot['shipping_method_id'])) {
                throw ValidationException::withMessages([
                    'order' => 'The order has no finalized shipping method snapshot.',
                ]);
            }

            if (Shipment::query()->where('order_id', $order->id)->exists()) {
                throw ValidationException::withMessages([
                    'shipment' => 'A shipment already exists for this order.',
                ]);
            }

            $shipment = Shipment::query()->create([
                'order_id' => $order->id,
                'shipping_method_id' => $shippingSnapshot['shipping_method_id'],
                'shipping_method_name' => $shippingSnapshot['method_name'],
                'carrier_name' => $data['carrier_name'],
                'tracking_number' => $data['tracking_number'] ?? null,
                'status' => 'pending',
                'estimate_min_days' => $shippingSnapshot['estimate_min_days'] ?? null,
                'estimate_max_days' => $shippingSnapshot['estimate_max_days'] ?? null,
                'created_by' => $user->id,
            ]);
            $order->update([
                'tracking_number' => $shipment->tracking_number,
            ]);

            $this->recordEvent(
                $shipment,
                'pending',
                $data['description'] ?? 'Shipment created.',
                null,
                (int) $user->id,
                now()
            );

            return $shipment->load('events');
        });
    }

    public function updateStatus(
        User $user,
        int $shipmentId,
        array $data,
        OrderAccessService $accessService,
        OrderStatusService $orderStatusService
    ): Shipment {
        return DB::transaction(function () use (
            $user,
            $shipmentId,
            $data,
            $accessService,
            $orderStatusService
        ): Shipment {
            $metadata = Shipment::query()->whereKey($shipmentId)->firstOrFail(['id', 'order_id']);
            $order = Order::query()->lockForUpdate()->findOrFail($metadata->order_id);

            if (! $accessService->canAccessStore($user, (int) $order->store_id)) {
                abort(404);
            }

            $shipment = Shipment::query()
                ->whereKey($shipmentId)
                ->lockForUpdate()
                ->firstOrFail();
            $oldStatus = $shipment->status;
            $newStatus = $data['status'];

            if (
                $oldStatus !== $newStatus
                && ! in_array($newStatus, self::TRANSITIONS[$oldStatus] ?? [], true)
            ) {
                throw ValidationException::withMessages([
                    'status' => "Shipment cannot transition from {$oldStatus} to {$newStatus}.",
                ]);
            }

            if (array_key_exists('tracking_number', $data)) {
                $shipment->tracking_number = $data['tracking_number'];
                $order->update(['tracking_number' => $data['tracking_number']]);
            }

            if ($newStatus === 'shipped' && $order->status === OrderStatus::PROCESSING) {
                $orderStatusService->changeStatus($order, OrderStatus::SHIPPED);
                $shipment->shipped_at = now();
            } elseif ($newStatus === 'shipped' && $order->status !== OrderStatus::SHIPPED) {
                throw ValidationException::withMessages([
                    'status' => 'The order must be processing before the shipment can be marked shipped.',
                ]);
            }

            if ($newStatus === 'delivered' && $order->status === OrderStatus::SHIPPED) {
                $orderStatusService->changeStatus($order, OrderStatus::DELIVERED);
                $shipment->delivered_at = now();
            } elseif ($newStatus === 'delivered' && $order->status !== OrderStatus::DELIVERED) {
                throw ValidationException::withMessages([
                    'status' => 'The order must be shipped before the shipment can be marked delivered.',
                ]);
            }

            $shipment->status = $newStatus;
            $shipment->save();
            $this->recordEvent(
                $shipment,
                $newStatus,
                $data['description'] ?? null,
                $data['location'] ?? null,
                (int) $user->id,
                isset($data['occurred_at']) ? Carbon::parse($data['occurred_at']) : now()
            );

            return $shipment->fresh(['events', 'order']);
        });
    }

    public function customerShipment(int $userId, int $orderId): Shipment
    {
        $shipment = Shipment::query()
            ->whereHas('order.orderGroup', fn ($query) => $query->where('user_id', $userId))
            ->with(['method:id,name,code', 'events'])
            ->where('order_id', $orderId)
            ->first();

        if (! $shipment) {
            abort(404);
        }

        return $shipment;
    }

    private function recordEvent(
        Shipment $shipment,
        string $status,
        ?string $description,
        ?string $location,
        int $userId,
        mixed $occurredAt
    ): void {
        ShipmentEvent::query()->create([
            'shipment_id' => $shipment->id,
            'status' => $status,
            'description' => $description,
            'location' => $location,
            'created_by' => $userId,
            'occurred_at' => $occurredAt,
        ]);
    }
}
