<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShippingMethod extends Model
{
    protected $fillable = [
        'name',
        'code',
        'description',
        'is_active',
        'calculation_type',
        'estimate_min_days',
        'estimate_max_days',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'estimate_min_days' => 'integer',
            'estimate_max_days' => 'integer',
        ];
    }

    public function rates(): HasMany
    {
        return $this->hasMany(ShippingRate::class);
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class);
    }
}
