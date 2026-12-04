<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SettlementHoldEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['settlement_hold_id', 'actor_id', 'event_type', 'from_status', 'to_status', 'reason', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Settlement hold events are immutable.'));
        static::deleting(fn () => throw new LogicException('Settlement hold events are immutable.'));
    }

    public function hold(): BelongsTo
    {
        return $this->belongsTo(SettlementHold::class, 'settlement_hold_id');
    }
}
