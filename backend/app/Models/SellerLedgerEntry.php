<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SellerLedgerEntry extends Model
{
    protected $fillable = [
        'store_id',
        'order_id',
        'order_group_id',
        'payment_refund_id',
        'payout_id',
        'entry_type',
        'balance_bucket',
        'direction',
        'amount_minor',
        'reference',
        'idempotency_reference',
        'description',
        'metadata',
        'created_at',
    ];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Seller ledger entries are immutable.'));
        static::deleting(fn () => throw new LogicException('Seller ledger entries are immutable.'));
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function orderGroup(): BelongsTo
    {
        return $this->belongsTo(OrderGroup::class);
    }

    public function paymentRefund(): BelongsTo
    {
        return $this->belongsTo(PaymentRefund::class);
    }

    public function payout(): BelongsTo
    {
        return $this->belongsTo(SellerPayout::class, 'payout_id');
    }
}
