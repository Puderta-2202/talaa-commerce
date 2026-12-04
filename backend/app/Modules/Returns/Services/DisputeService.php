<?php

namespace App\Modules\Returns\Services;

use App\Enums\DisputeStatus;
use App\Models\CustomerReturn;
use App\Models\Dispute;
use App\Models\DisputeEvent;
use App\Models\DisputeEvidence;
use App\Models\DisputeMessage;
use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Modules\Order\Services\OrderAccessService;
use App\Modules\Settlement\Services\SettlementService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class DisputeService
{
    public function __construct(
        private readonly SettlementService $settlements,
        private readonly OrderAccessService $orderAccess
    ) {}

    public function createCustomer(
        User $customer,
        int $orderId,
        array $data,
        array $files = []
    ): Dispute {
        return $this->create($customer, $orderId, 'customer', $data, $files);
    }

    public function createVendor(
        User $vendor,
        int $orderId,
        array $data,
        array $files = []
    ): Dispute {
        return $this->create($vendor, $orderId, 'vendor', $data, $files);
    }

    public function assign(Dispute $dispute, User $admin, ?User $assignee): Dispute
    {
        return DB::transaction(function () use ($dispute, $admin, $assignee): Dispute {
            $dispute = Dispute::query()->lockForUpdate()->findOrFail($dispute->id);
            if (in_array($dispute->status, [DisputeStatus::RESOLVED, DisputeStatus::REJECTED, DisputeStatus::CLOSED], true)) {
                abort(409, 'A closed dispute cannot be reassigned.');
            }
            if ($assignee !== null && ! $assignee->hasRole('admin') && ! $assignee->hasRole('super_admin')) {
                abort(422, 'The assigned user must have an administrator role.');
            }
            $from = $dispute->status;
            $dispute->update([
                'assigned_admin_id' => $assignee?->id,
                'status' => DisputeStatus::UNDER_REVIEW,
            ]);
            $this->event(
                $dispute,
                $from,
                DisputeStatus::UNDER_REVIEW,
                'assigned',
                (int) $admin->id,
                metadata: ['assigned_admin_id' => $assignee?->id]
            );

            return $dispute->fresh(['assignedAdmin', 'events', 'messages.actor']);
        });
    }

    public function adminRespond(
        Dispute $dispute,
        User $admin,
        string $message,
        ?string $awaitingParty = null,
        bool $internal = false
    ): Dispute {
        return DB::transaction(function () use ($dispute, $admin, $message, $awaitingParty, $internal): Dispute {
            $dispute = Dispute::query()->lockForUpdate()->findOrFail($dispute->id);
            $this->assertOpen($dispute);
            DisputeMessage::query()->create([
                'dispute_id' => $dispute->id,
                'actor_id' => $admin->id,
                'message' => trim($message),
                'is_internal' => $internal,
            ]);
            $from = $dispute->status;
            $to = match ($awaitingParty) {
                'customer' => DisputeStatus::AWAITING_CUSTOMER,
                'vendor' => DisputeStatus::AWAITING_VENDOR,
                default => $from,
            };
            if ($to !== $from) {
                $dispute->update(['status' => $to]);
                $this->event($dispute, $from, $to, 'information_requested', (int) $admin->id, $message);
            } else {
                $this->event($dispute, $from, $from, 'admin_response', (int) $admin->id, $message);
            }

            return $dispute->fresh(['messages.actor', 'events']);
        });
    }

    public function respond(Dispute $dispute, User $actor, string $message): Dispute
    {
        return DB::transaction(function () use ($dispute, $actor, $message): Dispute {
            $dispute = Dispute::query()->lockForUpdate()->findOrFail($dispute->id);
            $this->assertOpen($dispute);
            DisputeMessage::query()->create([
                'dispute_id' => $dispute->id,
                'actor_id' => $actor->id,
                'message' => trim($message),
                'is_internal' => false,
            ]);
            $from = $dispute->status;
            $to = in_array($from, [DisputeStatus::AWAITING_CUSTOMER, DisputeStatus::AWAITING_VENDOR], true)
                ? DisputeStatus::UNDER_REVIEW
                : $from;
            if ($to !== $from) {
                $dispute->update(['status' => $to]);
            }
            $this->event($dispute, $from, $to, 'party_response', (int) $actor->id);

            return $dispute->fresh(['messages.actor', 'events']);
        });
    }

    public function resolve(
        Dispute $dispute,
        User $admin,
        string $outcome,
        string $reason,
        bool $refundRecommended
    ): Dispute {
        return DB::transaction(function () use ($dispute, $admin, $outcome, $reason, $refundRecommended): Dispute {
            $dispute = Dispute::query()->lockForUpdate()->findOrFail($dispute->id);
            $this->assertOpen($dispute);
            if (! in_array($outcome, ['resolved', 'rejected'], true)) {
                abort(422, 'Dispute outcome must be resolved or rejected.');
            }
            if ($outcome === 'rejected' && $refundRecommended) {
                abort(422, 'A rejected dispute cannot recommend a refund.');
            }
            $from = $dispute->status;
            $to = DisputeStatus::from($outcome);
            $dispute->update([
                'status' => $to,
                'resolution' => $outcome,
                'resolution_reason' => trim($reason),
                'refund_recommended' => $refundRecommended,
                'resolved_by' => $admin->id,
                'resolved_at' => now(),
            ]);
            $this->event(
                $dispute,
                $from,
                $to,
                'resolved',
                (int) $admin->id,
                $reason,
                ['refund_recommended' => $refundRecommended]
            );
            if (! $refundRecommended) {
                $this->settlements->releaseHoldsForDispute(
                    (int) $dispute->id,
                    (int) $admin->id,
                    'Dispute resolved: '.trim($reason)
                );
            }

            return $dispute->fresh(['events', 'messages.actor']);
        });
    }

    public function close(Dispute $dispute, User $admin, string $reason): Dispute
    {
        return DB::transaction(function () use ($dispute, $admin, $reason): Dispute {
            $dispute = Dispute::query()->lockForUpdate()->findOrFail($dispute->id);
            if (! in_array($dispute->status, [DisputeStatus::RESOLVED, DisputeStatus::REJECTED], true)) {
                abort(409, 'Only resolved disputes can be closed.');
            }
            if ($dispute->refund_recommended
                && ($dispute->paymentRefund === null
                    || $dispute->paymentRefund->status->value !== 'success')) {
                abort(409, 'A refund-recommended dispute cannot close before provider-confirmed refund success.');
            }
            $from = $dispute->status;
            $dispute->update(['status' => DisputeStatus::CLOSED, 'closed_at' => now()]);
            $this->event($dispute, $from, DisputeStatus::CLOSED, 'closed', (int) $admin->id, $reason);
            $this->settlements->releaseHoldsForDispute(
                (int) $dispute->id,
                (int) $admin->id,
                'Dispute closed: '.trim($reason)
            );

            return $dispute->fresh(['events', 'messages.actor']);
        });
    }

    public function attachRefund(Dispute $dispute, int $refundId, User $admin): Dispute
    {
        return DB::transaction(function () use ($dispute, $refundId, $admin): Dispute {
            $dispute = Dispute::query()->lockForUpdate()->findOrFail($dispute->id);
            if ($dispute->status !== DisputeStatus::RESOLVED
                || ! $dispute->refund_recommended
                || $dispute->payment_refund_id !== null) {
                abort(409, 'Only a resolved dispute with a refund recommendation can be linked to a refund.');
            }
            $dispute->update(['payment_refund_id' => $refundId]);
            $this->event(
                $dispute,
                $dispute->status,
                $dispute->status,
                'refund_initiated',
                (int) $admin->id,
                metadata: ['payment_refund_id' => $refundId]
            );

            return $dispute->fresh(['paymentRefund']);
        });
    }

    public function completeAfterRefund(int $refundId): void
    {
        if (! Schema::hasTable('disputes')) {
            return;
        }
        $dispute = Dispute::query()
            ->where('payment_refund_id', $refundId)
            ->lockForUpdate()
            ->first();
        if ($dispute === null) {
            return;
        }
        if ($dispute->status !== DisputeStatus::RESOLVED || ! $dispute->refund_recommended) {
            abort(409, 'A successful refund is linked to a dispute that is not resolved for refund.');
        }
        $this->event(
            $dispute,
            $dispute->status,
            $dispute->status,
            'refund_completed',
            null,
            metadata: ['payment_refund_id' => $refundId]
        );
        $this->settlements->releaseHoldsForDispute(
            (int) $dispute->id,
            null,
            'Provider-confirmed dispute refund completed.'
        );
    }

    public function accessibleDisputes(User $user, string $scope): Builder
    {
        $query = Dispute::query()->with([
            'order:id,order_number,status,payment_status',
            'orderItem:id,order_id,product_name,variant_name',
            'customerReturn:id,reference,status',
            'evidence:id,dispute_id,uploaded_by,original_name,mime_type,size_bytes,created_at',
            'messages.actor:id,name',
            'events',
        ])->latest();
        if ($scope !== 'admin') {
            $query->with(['messages' => fn ($builder) => $builder
                ->where('is_internal', false)
                ->with('actor:id,name')]);
        }
        if ($scope === 'customer') {
            return $query->where('customer_id', $user->id);
        }
        if ($scope === 'vendor') {
            $storeIds = $this->orderAccess->accessibleStoreIds($user);

            return $query->when($storeIds !== null, fn (Builder $builder) => $builder->whereIn('store_id', $storeIds));
        }

        return $query;
    }

    private function create(
        User $actor,
        int $orderId,
        string $initiatorType,
        array $data,
        array $files
    ): Dispute {
        $storedPaths = [];
        try {
            return DB::transaction(function () use (
                $actor,
                $orderId,
                $initiatorType,
                $data,
                $files,
                &$storedPaths
            ): Dispute {
                $storeId = Order::query()->whereKey($orderId)->value('store_id');
                abort_if($storeId === null, 404);
                Store::query()->lockForUpdate()->findOrFail($storeId);
                $order = Order::query()->lockForUpdate()->findOrFail($orderId);
                $group = $order->orderGroup()->lockForUpdate()->firstOrFail();
                if ($initiatorType === 'customer') {
                    abort_unless((int) $group->user_id === (int) $actor->id, 404);
                } else {
                    abort_unless($this->orderAccess->canAccessStore($actor, (int) $order->store_id), 404);
                }
                $orderItemId = isset($data['order_item_id']) ? (int) $data['order_item_id'] : null;
                if ($orderItemId !== null && ! $order->items()->whereKey($orderItemId)->exists()) {
                    abort(404);
                }
                $returnId = isset($data['return_id']) ? (int) $data['return_id'] : null;
                if ($returnId !== null && ! CustomerReturn::query()
                    ->whereKey($returnId)
                    ->where('order_id', $order->id)
                    ->exists()) {
                    abort(404);
                }

                $dispute = Dispute::query()->create([
                    'reference' => 'DSP-'.now()->format('YmdHis').'-'.strtoupper(Str::random(8)),
                    'order_id' => $order->id,
                    'order_item_id' => $orderItemId,
                    'return_id' => $returnId,
                    'store_id' => $order->store_id,
                    'created_by' => $actor->id,
                    'customer_id' => $group->user_id,
                    'initiator_type' => $initiatorType,
                    'category' => trim($data['category']),
                    'description' => trim($data['description']),
                    'status' => DisputeStatus::OPEN,
                ]);
                $this->event($dispute, null, DisputeStatus::OPEN, 'opened', (int) $actor->id);

                if (app(ReturnService::class)
                    ->policy()->hold_settlement_on_dispute) {
                    $this->settlements->placeHold(
                        $order,
                        "dispute:{$dispute->id}",
                        "Open dispute {$dispute->reference}",
                        (int) $actor->id,
                        null,
                        (int) $dispute->id
                    );
                }

                foreach ($files as $file) {
                    if (! $file instanceof UploadedFile) {
                        continue;
                    }
                    $path = $file->store("disputes/{$dispute->id}", 'local');
                    if (! is_string($path) || $path === '') {
                        throw new RuntimeException('Dispute evidence could not be stored.');
                    }
                    $storedPaths[] = $path;
                    DisputeEvidence::query()->create([
                        'dispute_id' => $dispute->id,
                        'uploaded_by' => $actor->id,
                        'disk' => 'local',
                        'path' => $path,
                        'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                        'mime_type' => (string) $file->getMimeType(),
                        'size_bytes' => (int) $file->getSize(),
                    ]);
                }

                return $dispute->load(['evidence', 'messages.actor', 'events']);
            });
        } catch (Throwable $exception) {
            foreach ($storedPaths as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }
    }

    private function assertOpen(Dispute $dispute): void
    {
        if (in_array($dispute->status, [DisputeStatus::RESOLVED, DisputeStatus::REJECTED, DisputeStatus::CLOSED], true)) {
            abort(409, 'This dispute no longer accepts changes.');
        }
    }

    private function event(
        Dispute $dispute,
        DisputeStatus|string|null $from,
        DisputeStatus|string $to,
        string $type,
        ?int $actorId,
        ?string $reason = null,
        array $metadata = []
    ): void {
        DisputeEvent::query()->create([
            'dispute_id' => $dispute->id,
            'actor_id' => $actorId,
            'from_status' => $from instanceof DisputeStatus ? $from->value : $from,
            'to_status' => $to instanceof DisputeStatus ? $to->value : $to,
            'event_type' => $type,
            'reason' => $reason,
            'metadata' => $metadata === [] ? null : $metadata,
            'created_at' => now(),
        ]);
    }
}
