<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentReconciliation extends Model
{
    protected $fillable = [
        'provider',
        'provider_transaction_id',
        'payment_id',
        'internal_amount',
        'provider_amount',
        'currency',
        'outcome',
        'source',
        'details',
        'checked_at',
    ];

    protected function casts(): array
    {
        return [
            'internal_amount' => 'decimal:2',
            'provider_amount' => 'decimal:2',
            'details' => 'array',
            'checked_at' => 'datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
