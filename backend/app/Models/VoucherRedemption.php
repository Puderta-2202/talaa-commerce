<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VoucherRedemption extends Model
{
    protected $fillable = [
        'voucher_id',
        'user_id',
        'order_group_id',
        'discount_minor',
        'seller_funded_minor',
        'platform_funded_minor',
        'redeemed_at',
    ];

    protected function casts(): array
    {
        return [
            'discount_minor' => 'integer',
            'seller_funded_minor' => 'integer',
            'platform_funded_minor' => 'integer',
            'redeemed_at' => 'datetime',
        ];
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function orderGroup(): BelongsTo
    {
        return $this->belongsTo(OrderGroup::class);
    }
}
