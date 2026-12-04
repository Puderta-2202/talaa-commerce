<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PaymentRefundOrderAllocation extends Model
{
    protected $fillable = [
        'payment_refund_id',
        'order_id',
        'refund_amount_minor',
        'seller_debit_minor',
        'platform_funded_minor',
        'other_refund_minor',
        'allocated_by',
    ];

    protected function casts(): array
    {
        return [
            'refund_amount_minor' => 'integer',
            'seller_debit_minor' => 'integer',
            'platform_funded_minor' => 'integer',
            'other_refund_minor' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Refund allocations are immutable.'));
        static::deleting(fn () => throw new LogicException('Refund allocations are immutable.'));
    }

    public function refund(): BelongsTo
    {
        return $this->belongsTo(PaymentRefund::class, 'payment_refund_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function allocator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'allocated_by');
    }
}
