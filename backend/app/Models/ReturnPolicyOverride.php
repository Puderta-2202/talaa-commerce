<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReturnPolicyOverride extends Model
{
    protected $fillable = ['product_id', 'category_id', 'is_returnable', 'return_window_days', 'updated_by'];

    protected function casts(): array
    {
        return [
            'is_returnable' => 'boolean',
            'return_window_days' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
