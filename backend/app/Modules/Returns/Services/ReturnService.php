<?php

namespace App\Modules\Returns\Services;

use App\Enums\OrderPaymentStatus;
use App\Enums\ReturnStatus;
use App\Models\CustomerReturn;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ReturnEvent;
use App\Models\ReturnEvidence;
use App\Models\ReturnItem;
use App\Models\ReturnPolicy;
use App\Models\ReturnPolicyOverride;
use App\Models\Store;
use App\Models\User;
use App\Modules\Order\Services\OrderAccessService;
use App\Modules\Settlement\Services\SettlementService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class ReturnService
{
    public function __construct(
        private readonly SettlementService $settlements
    ) {}

    public function policy(): ReturnPolicy
    {
        return ReturnPolicy::query()->firstOrCreate(
            ['id' => 1],
            [
                'return_window_days' => null,
                'vendor_response_hours' => null,
                'dispute_resolution_hours' => null,
                'eligible_order_statuses' => ['delivered', 'completed'],
                'reason_categories' => [],
                'hold_settlement_on_return' => false,
                'hold_settlement_on_dispute' => false,
            ]
        );
    }

    public function updatePolicy(array $data): ReturnPolicy
    {
        return DB::transaction(function () use ($data): ReturnPolicy {
            $policy = ReturnPolicy::query()->lockForUpdate()->find(1);
            if ($policy === null) {
                $policy = $this->policy();
                $policy = ReturnPolicy::query()->lockForUpdate()->findOrFail(1);
            }
            $policy->update($data);

            return $policy->fresh();
        });
    }

    public function saveOverride(array $data, User $actor): ReturnPolicyOverride
    {
        return DB::transaction(function () use ($data, $actor): ReturnPolicyOverride {
            $query = ReturnPolicyOverride::query()->lockForUpdate();
            if (isset($data['product_id'])) {
                $query->where('product_id', $data['product_id']);
            } else {
                $query->where('category_id', $data['category_id']);
            }
            $override = $query->first();
            if ($override === null) {
                $override = new ReturnPolicyOverride;
            }
            $override->fill([
                'product_id' => $data['product_id'] ?? null,
                'category_id' => $data['category_id'] ?? null,
                'is_returnable' => $data['is_returnable'],
                'return_window_days' => $data['return_window_days'] ?? null,
                'updated_by' => $actor->id,
            ]);
            $override->save();

            return $override->fresh(['product', 'category']);
        });
    }

    public function create(
        User $customer,
        int $orderId,
        array $data,
        array $evidenceFiles = []
    ): CustomerReturn {
        $storedPaths = [];
        try {
            return DB::transaction(function () use (
                $customer,
                $orderId,
                $data,
                $evidenceFiles,
                &$storedPaths
            ): CustomerReturn {
                $storeId = Order::query()->whereKey($orderId)->value('store_id');
                abort_if($storeId === null, 404);
                Store::query()->lockForUpdate()->findOrFail($storeId);
                $order = Order::query()->lockForUpdate()->findOrFail($orderId);
                $group = $order->orderGroup()->lockForUpdate()->firstOrFail();
                abort_unless((int) $group->user_id === (int) $customer->id, 404);
                $policy = $this->policy();

                if (! in_array($order->status->value, $policy->eligible_order_statuses ?? [], true)
                    || ! in_array($order->payment_status, [
                        OrderPaymentStatus::PAID,
                        OrderPaymentStatus::PARTIALLY_REFUNDED,
                    ], true)) {
                    throw ValidationException::withMessages([
                        'order' => 'This order is not eligible for return under the configured policy.',
                    ]);
                }

                if ($policy->reason_categories !== []
                    && ! in_array($data['reason_code'] ?? null, $policy->reason_categories, true)) {
                    throw ValidationException::withMessages([
                        'reason_code' => 'Choose a reason from the configured return categories.',
                    ]);
                }

                $items = $this->validateRequestedItems($order, $data['items']);
                $return = CustomerReturn::query()->create([
                    'reference' => $this->reference('RET'),
                    'order_id' => $order->id,
                    'customer_id' => $customer->id,
                    'store_id' => $order->store_id,
                    'reason_code' => $data['reason_code'] ?? null,
                    'reason' => trim($data['reason']),
                    'description' => $data['description'] ?? null,
                    'status' => ReturnStatus::REQUESTED,
                ]);
                foreach ($items as $item) {
                    ReturnItem::query()->create([
                        'return_id' => $return->id,
                        'order_item_id' => $item['order_item_id'],
                        'requested_quantity' => $item['quantity'],
                    ]);
                }
                $this->event($return, null, ReturnStatus::REQUESTED, 'requested', $customer->id);

                if ($policy->hold_settlement_on_return) {
                    $this->settlements->placeHold(
                        $order,
                        "return:{$return->id}",
                        "Open customer return {$return->reference}",
                        (int) $customer->id,
                        (int) $return->id
                    );
                }

                foreach ($evidenceFiles as $file) {
                    if (! $file instanceof UploadedFile) {
                        continue;
                    }
                    $path = $file->store("returns/{$return->id}", 'local');
                    if (! is_string($path) || $path === '') {
                        throw new RuntimeException('Return evidence could not be stored.');
                    }
                    $storedPaths[] = $path;
                    ReturnEvidence::query()->create([
                        'return_id' => $return->id,
                        'uploaded_by' => $customer->id,
                        'disk' => 'local',
                        'path' => $path,
                        'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                        'mime_type' => (string) $file->getMimeType(),
                        'size_bytes' => (int) $file->getSize(),
                    ]);
                }

                return $return->load(['items.orderItem', 'evidence', 'events']);
            });
        } catch (Throwable $exception) {
            foreach ($storedPaths as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }
    }

    public function review(
        CustomerReturn $return,
        User $vendor,
        bool $approve,
        ?string $reason = null
    ): CustomerReturn {
        return DB::transaction(function () use ($return, $vendor, $approve, $reason): CustomerReturn {
            $return = CustomerReturn::query()->lockForUpdate()->findOrFail($return->id);
            $this->assertStatus($return, ReturnStatus::REQUESTED);
            $to = $approve ? ReturnStatus::APPROVED : ReturnStatus::REJECTED;
            if (! $approve && trim((string) $reason) === '') {
                throw ValidationException::withMessages([
                    'rejection_reason' => 'A rejection reason is required.',
                ]);
            }
            $return->update([
                'status' => $to,
                'reviewed_by' => $vendor->id,
                'reviewed_at' => now(),
                'rejection_reason' => $approve ? null : trim((string) $reason),
            ]);
            $this->event(
                $return,
                ReturnStatus::REQUESTED,
                $to,
                $approve ? 'approved' : 'rejected',
                (int) $vendor->id,
                $reason
            );
            if ($approve) {
                $return->update(['status' => ReturnStatus::AWAITING_SHIPMENT]);
                $this->event(
                    $return,
                    ReturnStatus::APPROVED,
                    ReturnStatus::AWAITING_SHIPMENT,
                    'awaiting_return_shipment',
                    (int) $vendor->id
                );
            }
            if (! $approve) {
                $this->settlements->releaseHoldsForReturn(
                    (int) $return->id,
                    (int) $vendor->id,
                    'Return rejected: '.trim((string) $reason)
                );
            }

            return $return->fresh(['items.orderItem', 'evidence', 'events']);
        });
    }

    public function submitShipment(
        CustomerReturn $return,
        User $customer,
        string $carrier,
        string $trackingNumber
    ): CustomerReturn {
        return DB::transaction(function () use ($return, $customer, $carrier, $trackingNumber): CustomerReturn {
            $return = CustomerReturn::query()->lockForUpdate()->findOrFail($return->id);
            abort_unless((int) $return->customer_id === (int) $customer->id, 404);
            $this->assertStatus($return, ReturnStatus::AWAITING_SHIPMENT);
            $return->update([
                'status' => ReturnStatus::RETURN_SHIPPED,
                'return_carrier' => trim($carrier),
                'return_tracking_number' => trim($trackingNumber),
                'return_shipped_at' => now(),
            ]);
            $this->event(
                $return,
                ReturnStatus::AWAITING_SHIPMENT,
                ReturnStatus::RETURN_SHIPPED,
                'return_shipped',
                (int) $customer->id
            );

            return $return->fresh(['items.orderItem', 'events']);
        });
    }

    public function receive(CustomerReturn $return, User $vendor): CustomerReturn
    {
        return DB::transaction(function () use ($return, $vendor): CustomerReturn {
            $return = CustomerReturn::query()->lockForUpdate()->findOrFail($return->id);
            $this->assertStatus($return, ReturnStatus::RETURN_SHIPPED);
            $return->update([
                'status' => ReturnStatus::RETURN_RECEIVED,
                'return_received_at' => now(),
            ]);
            $this->event(
                $return,
                ReturnStatus::RETURN_SHIPPED,
                ReturnStatus::RETURN_RECEIVED,
                'return_received',
                (int) $vendor->id
            );

            return $return->fresh(['items.orderItem', 'events']);
        });
    }

    public function inspect(
        CustomerReturn $return,
        User $vendor,
        array $acceptedItems,
        ?string $notes
    ): CustomerReturn {
        return DB::transaction(function () use ($return, $vendor, $acceptedItems, $notes): CustomerReturn {
            $return = CustomerReturn::query()->lockForUpdate()->findOrFail($return->id);
            if (! in_array($return->status, [ReturnStatus::RETURN_RECEIVED, ReturnStatus::INSPECTING], true)) {
                $this->invalidStatus();
            }
            $items = $return->items()->lockForUpdate()->get()->keyBy('id');
            $inspectionStartedFrom = $return->status;
            if ($return->status === ReturnStatus::RETURN_RECEIVED) {
                $return->update(['status' => ReturnStatus::INSPECTING]);
                $this->event(
                    $return,
                    $inspectionStartedFrom,
                    ReturnStatus::INSPECTING,
                    'inspection_started',
                    (int) $vendor->id
                );
            }
            if (count($acceptedItems) !== $items->count()) {
                throw ValidationException::withMessages([
                    'items' => 'Inspection must include every returned item.',
                ]);
            }
            $acceptedTotal = 0;
            $requestedTotal = 0;
            foreach ($acceptedItems as $result) {
                $item = $items->get((int) $result['return_item_id']);
                if ($item === null || (int) $result['accepted_quantity'] > (int) $item->requested_quantity) {
                    throw ValidationException::withMessages([
                        'items' => 'Accepted quantity must reference a return item and not exceed its requested quantity.',
                    ]);
                }
                $quantity = (int) $result['accepted_quantity'];
                $item->update(['accepted_quantity' => $quantity]);
                $acceptedTotal += $quantity;
                $requestedTotal += (int) $item->requested_quantity;
            }
            $to = match (true) {
                $acceptedTotal === 0 => ReturnStatus::REJECTED,
                $acceptedTotal === $requestedTotal => ReturnStatus::ACCEPTED,
                default => ReturnStatus::PARTIALLY_ACCEPTED,
            };
            $from = ReturnStatus::INSPECTING;
            $return->update([
                'status' => $to,
                'inspection_notes' => $notes,
                'inspected_by' => $vendor->id,
                'inspected_at' => now(),
                'rejection_reason' => $to === ReturnStatus::REJECTED
                    ? ($notes ?: 'No returned quantity was accepted after inspection.')
                    : $return->rejection_reason,
            ]);
            $this->event(
                $return,
                $from,
                $to,
                'inspection_completed',
                (int) $vendor->id,
                $notes,
                ['accepted_quantity' => $acceptedTotal, 'requested_quantity' => $requestedTotal]
            );
            if ($to === ReturnStatus::REJECTED) {
                $this->settlements->releaseHoldsForReturn(
                    (int) $return->id,
                    (int) $vendor->id,
                    'Return inspection rejected: '.($notes ?? 'no items accepted')
                );
            }

            return $return->fresh(['items.orderItem', 'events']);
        });
    }

    public function cancel(CustomerReturn $return, User $customer): CustomerReturn
    {
        return DB::transaction(function () use ($return, $customer): CustomerReturn {
            $return = CustomerReturn::query()->lockForUpdate()->findOrFail($return->id);
            abort_unless((int) $return->customer_id === (int) $customer->id, 404);
            if (! in_array($return->status, [
                ReturnStatus::REQUESTED,
                ReturnStatus::AWAITING_SHIPMENT,
            ], true)) {
                $this->invalidStatus();
            }
            $from = $return->status;
            $return->update([
                'status' => ReturnStatus::CANCELLED,
                'cancelled_at' => now(),
            ]);
            $this->event($return, $from, ReturnStatus::CANCELLED, 'cancelled', (int) $customer->id);
            $this->settlements->releaseHoldsForReturn(
                (int) $return->id,
                (int) $customer->id,
                'Return cancelled by customer.'
            );

            return $return->fresh(['items.orderItem', 'events']);
        });
    }

    public function refundableAmountMinor(CustomerReturn $return): int
    {
        $return->loadMissing('items.orderItem');
        if (! in_array($return->status, [ReturnStatus::ACCEPTED, ReturnStatus::PARTIALLY_ACCEPTED], true)) {
            throw ValidationException::withMessages([
                'return' => 'Only accepted return quantities can be refunded.',
            ]);
        }

        $amount = 0;
        foreach ($return->items as $item) {
            $accepted = (int) ($item->accepted_quantity ?? 0);
            if ($accepted === 0) {
                continue;
            }
            $orderItem = $item->orderItem;
            $lineTotalMinor = $this->amountToMinor((string) $orderItem->total);
            $amount += intdiv($lineTotalMinor * $accepted, (int) $orderItem->quantity);
        }

        return $amount;
    }

    public function attachRefund(CustomerReturn $return, int $refundId, User $actor): CustomerReturn
    {
        return DB::transaction(function () use ($return, $refundId, $actor): CustomerReturn {
            $return = CustomerReturn::query()->lockForUpdate()->findOrFail($return->id);
            if (! in_array($return->status, [ReturnStatus::ACCEPTED, ReturnStatus::PARTIALLY_ACCEPTED], true)
                || $return->payment_refund_id !== null) {
                throw ValidationException::withMessages([
                    'return' => 'This return is not eligible for a new refund.',
                ]);
            }
            $return->update(['payment_refund_id' => $refundId]);
            $this->event(
                $return,
                $return->status,
                $return->status,
                'refund_initiated',
                (int) $actor->id,
                metadata: ['payment_refund_id' => $refundId]
            );

            return $return->fresh(['paymentRefund']);
        });
    }

    public function completeAfterRefund(int $refundId): void
    {
        if (! Schema::hasTable('returns')) {
            return;
        }

        $return = CustomerReturn::query()
            ->where('payment_refund_id', $refundId)
            ->lockForUpdate()
            ->first();
        if ($return === null || $return->status === ReturnStatus::COMPLETED) {
            return;
        }
        if (! in_array($return->status, [ReturnStatus::ACCEPTED, ReturnStatus::PARTIALLY_ACCEPTED], true)) {
            throw ValidationException::withMessages([
                'return' => 'A successful refund is linked to a return that is not accepted.',
            ]);
        }
        $from = $return->status;
        $return->update(['status' => ReturnStatus::COMPLETED, 'completed_at' => now()]);
        $this->event($return, $from, ReturnStatus::COMPLETED, 'refund_completed', null, metadata: [
            'payment_refund_id' => $refundId,
        ]);
        $this->settlements->releaseHoldsForReturn(
            (int) $return->id,
            null,
            'Provider-confirmed return refund completed.'
        );
    }

    public function accessibleReturns(User $user, bool $vendor = false): Builder
    {
        $query = CustomerReturn::query()->with([
            'items.orderItem:id,order_id,product_name,variant_name,quantity,total',
            'evidence:id,return_id,uploaded_by,original_name,mime_type,size_bytes,created_at',
            'events',
        ])->latest();
        if ($vendor) {
            $storeIds = app(OrderAccessService::class)
                ->accessibleStoreIds($user);

            return $query->when($storeIds !== null, fn (Builder $builder) => $builder->whereIn('store_id', $storeIds));
        }

        return $query->where('customer_id', $user->id);
    }

    private function validateRequestedItems(Order $order, array $requestedItems): array
    {
        $orderItems = $order->items()->lockForUpdate()->get()->keyBy('id');
        $normalized = [];
        foreach ($requestedItems as $requested) {
            $item = $orderItems->get((int) $requested['order_item_id']);
            if ($item === null) {
                throw ValidationException::withMessages([
                    'items' => 'Every item must belong to the requested order.',
                ]);
            }
            $this->assertItemReturnable($item);
            $reserved = ReturnItem::query()
                ->where('order_item_id', $item->id)
                ->whereHas('customerReturn', function (Builder $query): void {
                    $query->whereNotIn('status', [
                        ReturnStatus::REJECTED->value,
                        ReturnStatus::CANCELLED->value,
                    ]);
                })
                ->get()
                ->sum(function (ReturnItem $returnItem): int {
                    $status = $returnItem->customerReturn()->value('status');

                    return in_array($status, [
                        ReturnStatus::COMPLETED->value,
                        ReturnStatus::ACCEPTED->value,
                        ReturnStatus::PARTIALLY_ACCEPTED->value,
                    ], true)
                        ? (int) ($returnItem->accepted_quantity ?? 0)
                        : (int) $returnItem->requested_quantity;
                });
            if ((int) $requested['quantity'] + $reserved > (int) $item->quantity) {
                throw ValidationException::withMessages([
                    'items' => "Requested return quantity exceeds the remaining eligible quantity for order item {$item->id}.",
                ]);
            }
            $normalized[] = [
                'order_item_id' => (int) $item->id,
                'quantity' => (int) $requested['quantity'],
            ];
        }

        return $normalized;
    }

    private function assertItemReturnable(OrderItem $item): void
    {
        $policy = $this->policy();
        $product = $item->product_id === null ? null : Product::withTrashed()->find($item->product_id);
        $override = ReturnPolicyOverride::query()
            ->where(function (Builder $query) use ($item, $product): void {
                if ($item->product_id !== null) {
                    $query->where('product_id', $item->product_id);
                    if ($product !== null) {
                        $query->orWhere('category_id', $product->category_id);
                    }
                } elseif ($product !== null) {
                    $query->where('category_id', $product->category_id);
                }
            })
            ->orderByRaw('CASE WHEN product_id IS NOT NULL THEN 0 ELSE 1 END')
            ->first();
        if ($override !== null && ! $override->is_returnable) {
            throw ValidationException::withMessages([
                'items' => "Product for order item {$item->id} is not returnable.",
            ]);
        }
        $window = $override?->return_window_days ?? $policy->return_window_days;
        if ($window === null || $window <= 0) {
            throw ValidationException::withMessages([
                'items' => 'No active return window is configured for this item.',
            ]);
        }
        $order = $item->order;
        $deliveredAt = $order?->delivered_at ?? $order?->shipment()->value('delivered_at');
        if ($deliveredAt === null
            || now()->greaterThan(Carbon::parse($deliveredAt)->addDays($window))) {
            throw ValidationException::withMessages([
                'items' => "The return period has expired for order item {$item->id}.",
            ]);
        }
    }

    private function event(
        CustomerReturn $return,
        ReturnStatus|string|null $from,
        ReturnStatus|string $to,
        string $type,
        ?int $actorId,
        ?string $reason = null,
        array $metadata = []
    ): void {
        ReturnEvent::query()->create([
            'return_id' => $return->id,
            'actor_id' => $actorId,
            'from_status' => $from instanceof ReturnStatus ? $from->value : $from,
            'to_status' => $to instanceof ReturnStatus ? $to->value : $to,
            'event_type' => $type,
            'reason' => $reason,
            'metadata' => $metadata === [] ? null : $metadata,
            'created_at' => now(),
        ]);
    }

    private function assertStatus(CustomerReturn $return, ReturnStatus $expected): void
    {
        if ($return->status !== $expected) {
            $this->invalidStatus();
        }
    }

    private function invalidStatus(): never
    {
        throw ValidationException::withMessages([
            'status' => 'The return is not in a state that permits this action.',
        ]);
    }

    private function amountToMinor(string $amount): int
    {
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', trim($amount))) {
            throw new RuntimeException('Invalid amount in the immutable order item record.');
        }
        [$whole, $fraction] = array_pad(explode('.', trim($amount), 2), 2, '0');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    private function reference(string $prefix): string
    {
        return $prefix.'-'.now()->format('YmdHis').'-'.strtoupper(Str::random(8));
    }
}
