<?php

namespace App\Models;

use App\Enums\ReturnStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerReturn extends Model
{
    protected $table = 'returns';

    protected $fillable = [
        'reference',
        'order_id',
        'customer_id',
        'store_id',
        'reason_code',
        'reason',
        'description',
        'status',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
        'return_carrier',
        'return_tracking_number',
        'return_shipped_at',
        'return_received_at',
        'inspection_notes',
        'inspected_by',
        'inspected_at',
        'payment_refund_id',
        'completed_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => ReturnStatus::class,
            'reviewed_at' => 'datetime',
            'return_shipped_at' => 'datetime',
            'return_received_at' => 'datetime',
            'inspected_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ReturnItem::class, 'return_id');
    }

    public function evidence(): HasMany
    {
        return $this->hasMany(ReturnEvidence::class, 'return_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ReturnEvent::class, 'return_id')->orderBy('id');
    }

    public function paymentRefund(): BelongsTo
    {
        return $this->belongsTo(PaymentRefund::class);
    }

    public function disputes(): HasMany
    {
        return $this->hasMany(Dispute::class, 'return_id');
    }
}
