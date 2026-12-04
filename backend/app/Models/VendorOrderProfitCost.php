<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VendorOrderProfitCost extends Model
{
    protected $fillable = [
        'order_id',
        'store_id',
        'updated_by',
        'cogs_idr',
        'packing_idr',
        'advertising_idr',
    ];

    protected function casts(): array
    {
        return [
            'cogs_idr' => 'integer',
            'packing_idr' => 'integer',
            'advertising_idr' => 'integer',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
