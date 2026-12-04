<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SettlementPolicy extends Model
{
    protected $fillable = [
        'eligible_order_statuses',
        'require_shipment_delivered',
        'release_delay_days',
        'block_pending_refunds',
    ];

    protected function casts(): array
    {
        return [
            'eligible_order_statuses' => 'array',
            'require_shipment_delivered' => 'boolean',
            'release_delay_days' => 'integer',
            'block_pending_refunds' => 'boolean',
        ];
    }
}
