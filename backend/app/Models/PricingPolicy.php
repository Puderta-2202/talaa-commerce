<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PricingPolicy extends Model
{
    protected $fillable = [
        'scope',
        'scope_key',
        'store_id',
        'category_id',
        'is_active',
        'commission_rate_bps',
        'service_fee_rate_bps',
        'fixed_fee_idr',
        'fixed_fee_basis',
        'seller_discount_rate_bps',
        'store_voucher_rate_bps',
        'platform_voucher_rate_bps',
        'buyer_service_fee_rate_bps',
        'buyer_fixed_fee_per_unit_idr',
        'tax_rate_bps',
        'tax_basis',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'commission_rate_bps' => 'integer',
            'service_fee_rate_bps' => 'integer',
            'fixed_fee_idr' => 'integer',
            'fixed_fee_basis' => 'string',
            'seller_discount_rate_bps' => 'integer',
            'store_voucher_rate_bps' => 'integer',
            'platform_voucher_rate_bps' => 'integer',
            'buyer_service_fee_rate_bps' => 'integer',
            'buyer_fixed_fee_per_unit_idr' => 'integer',
            'tax_rate_bps' => 'integer',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
