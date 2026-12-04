<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SettlementHold extends Model
{
    protected $fillable = [
        'store_id', 'order_id', 'return_id', 'dispute_id', 'idempotency_reference', 'reason',
        'status', 'payout_at_risk', 'created_by', 'released_by', 'release_reason', 'released_at',
    ];

    protected function casts(): array
    {
        return ['released_at' => 'datetime', 'payout_at_risk' => 'boolean'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function customerReturn(): BelongsTo
    {
        return $this->belongsTo(CustomerReturn::class, 'return_id');
    }

    public function dispute(): BelongsTo
    {
        return $this->belongsTo(Dispute::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(SettlementHoldEvent::class)->orderBy('id');
    }
}
