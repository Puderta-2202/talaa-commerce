<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SellerApplicationReview extends Model
{
    protected $fillable = [
        'seller_application_id',
        'reviewer_id',
        'action',
        'notes',
    ];

    public function application(): BelongsTo
    {
        return $this->belongsTo(
            SellerApplication::class,
            'seller_application_id'
        );
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}