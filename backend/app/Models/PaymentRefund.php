<?php

namespace App\Models;

use App\Enums\PaymentRefundStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentRefund extends Model
{
    protected $fillable = [
        'payment_id',
        'payment_transaction_id',
        'idempotency_key',
        'request_hash',
        'provider_idempotency_key',
        'provider_request_hash',
        'refund_number',
        'provider_refund_id',
        'amount',
        'reason',
        'response_payload',
        'status',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => PaymentRefundStatus::class,
            'response_payload' => 'array',
            'amount' => 'decimal:2',
            'processed_at' => 'datetime',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function paymentTransaction(): BelongsTo
    {
        return $this->belongsTo(
            PaymentTransaction::class
        );
    }

    public function orderAllocations(): HasMany
    {
        return $this->hasMany(PaymentRefundOrderAllocation::class);
    }

    public function customerReturns(): HasMany
    {
        return $this->hasMany(CustomerReturn::class);
    }
}
