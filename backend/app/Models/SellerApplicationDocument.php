<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SellerApplicationDocument extends Model
{
    protected $fillable = [
        'seller_application_id',
        'document_type',
        'file_path',
        'original_filename',
        'mime_type',
        'file_size',
    ];

    public function application(): BelongsTo
    {
        return $this->belongsTo(
            SellerApplication::class,
            'seller_application_id'
        );
    }
}