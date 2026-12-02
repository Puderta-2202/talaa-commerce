<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Enums\PaymentRefundStatus;

class PaymentRefund extends Model
{
    protected $fillable = [
        'payment_id',
        'payment_transaction_id',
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
}
