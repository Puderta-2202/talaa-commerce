<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class DisputeEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['dispute_id', 'actor_id', 'from_status', 'to_status', 'event_type', 'reason', 'metadata', 'created_at'];

    protected function casts(): array
    {
        return ['metadata' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Dispute events are immutable.'));
        static::deleting(fn () => throw new LogicException('Dispute events are immutable.'));
    }

    public function dispute(): BelongsTo
    {
        return $this->belongsTo(Dispute::class);
    }
}
