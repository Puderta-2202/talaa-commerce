<?php

namespace App\Modules\Order\Services;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderStatusService
{
    /**
     * Allowed order status transitions.
     */
    private const TRANSITIONS = [
        'pending' => ['confirmed', 'cancelled'],
        'confirmed' => ['processing', 'cancelled'],
        'processing' => ['shipped', 'cancelled'],
        'shipped' => ['delivered'],
        'delivered' => ['completed'],
        'completed' => [],
        'cancelled' => [],
    ];

    /**
     * Change order status.
     */
    public function changeStatus(
        Order $order,
        OrderStatus $newStatus
    ): Order {
        return DB::transaction(function () use ($order, $newStatus) {
            $order = Order::query()
                ->lockForUpdate()
                ->findOrFail($order->id);

            $currentStatus = $order->status;

            if ($currentStatus === $newStatus) {
                return $order;
            }

            $allowedTransitions = self::TRANSITIONS[
                $currentStatus->value
            ] ?? [];

            if (! in_array($newStatus->value, $allowedTransitions, true)) {
                throw ValidationException::withMessages([
                    'status' => sprintf(
                        'Order cannot transition from %s to %s.',
                        $currentStatus->value,
                        $newStatus->value
                    ),
                ]);
            }

            $timestamps = match ($newStatus) {
                OrderStatus::CONFIRMED => [
                    'confirmed_at' => now(),
                ],
                OrderStatus::PROCESSING => [
                    'processing_at' => now(),
                ],
                OrderStatus::SHIPPED => [
                    'shipped_at' => now(),
                ],
                OrderStatus::DELIVERED => [
                    'delivered_at' => now(),
                ],
                OrderStatus::CANCELLED => [
                    'cancelled_at' => now(),
                ],
                default => [],
            };

            $order->update([
                'status' => $newStatus,
                ...$timestamps,
            ]);

            return $order->fresh();
        });
    }
}
