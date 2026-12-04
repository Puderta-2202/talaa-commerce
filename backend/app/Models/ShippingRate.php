<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShippingRate extends Model
{
    protected $fillable = [
        'shipping_method_id',
        'shipping_zone_id',
        'base_amount',
        'amount_per_weight_unit',
        'product_weight_unit',
        'minimum_weight',
        'maximum_weight',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'base_amount' => 'decimal:2',
            'amount_per_weight_unit' => 'decimal:2',
            'minimum_weight' => 'decimal:2',
            'maximum_weight' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function method(): BelongsTo
    {
        return $this->belongsTo(ShippingMethod::class, 'shipping_method_id');
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(ShippingZone::class, 'shipping_zone_id');
    }
}
