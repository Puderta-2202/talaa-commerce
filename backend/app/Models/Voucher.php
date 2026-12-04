<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Voucher extends Model
{
    protected $fillable = [
        'code',
        'name',
        'description',
        'sponsor',
        'store_id',
        'created_by',
        'discount_type',
        'discount_value_bps',
        'discount_value_minor',
        'maximum_discount_minor',
        'minimum_purchase_minor',
        'min_eligible_items',
        'starts_at',
        'ends_at',
        'usage_limit',
        'per_user_usage_limit',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'discount_value_bps' => 'integer',
            'discount_value_minor' => 'integer',
            'maximum_discount_minor' => 'integer',
            'minimum_purchase_minor' => 'integer',
            'min_eligible_items' => 'integer',
            'usage_limit' => 'integer',
            'per_user_usage_limit' => 'integer',
            'is_active' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function stores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class, 'voucher_stores');
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'voucher_products');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'voucher_categories');
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(VoucherRedemption::class);
    }
}
