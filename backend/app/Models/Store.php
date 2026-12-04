<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Store extends Model
{
    protected $fillable = [
        'seller_application_id',
        'owner_id',
        'name',
        'slug',
        'description',
        'logo_path',
        'banner_path',
        'email',
        'phone',
        'website',
        'status',
        'activated_at',
    ];

    protected function casts(): array
    {
        return [
            'activated_at' => 'datetime',
        ];
    }

    public function sellerApplication(): BelongsTo
    {
        return $this->belongsTo(SellerApplication::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(StoreMember::class);
    }
    public function reviews(): HasMany
    {
        return $this->hasMany(StoreReview::class);
    }
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
    public function inventories(): HasMany
    {
        return $this->hasMany(Inventory::class);
    }
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function settlementHolds(): HasMany
    {
        return $this->hasMany(SettlementHold::class);
    }

    public function sellerLedgerEntries(): HasMany
    {
        return $this->hasMany(SellerLedgerEntry::class);
    }

    public function sellerPayouts(): HasMany
    {
        return $this->hasMany(SellerPayout::class);
    }
}
