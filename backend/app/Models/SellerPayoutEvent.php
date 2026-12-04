<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SellerPayoutEvent extends Model
{
    protected $fillable = [
        'payout_id',
        'actor_id',
        'from_status',
        'to_status',
        'reason',
        'transfer_reference',
        'evidence_reference',
        'metadata',
    ];

    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Payout audit events are immutable.'));
        static::deleting(fn () => throw new LogicException('Payout audit events are immutable.'));
    }

    public function payout(): BelongsTo
    {
        return $this->belongsTo(SellerPayout::class, 'payout_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
