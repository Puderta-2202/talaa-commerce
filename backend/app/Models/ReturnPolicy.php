<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReturnPolicy extends Model
{
    protected $fillable = [
        'return_window_days',
        'vendor_response_hours',
        'dispute_resolution_hours',
        'eligible_order_statuses',
        'reason_categories',
        'hold_settlement_on_return',
        'hold_settlement_on_dispute',
    ];

    protected function casts(): array
    {
        return [
            'return_window_days' => 'integer',
            'vendor_response_hours' => 'integer',
            'dispute_resolution_hours' => 'integer',
            'eligible_order_statuses' => 'array',
            'reason_categories' => 'array',
            'hold_settlement_on_return' => 'boolean',
            'hold_settlement_on_dispute' => 'boolean',
        ];
    }
}
