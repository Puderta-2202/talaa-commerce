<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ReturnEvidence extends Model
{
    protected $hidden = ['disk', 'path'];

    protected $fillable = ['return_id', 'uploaded_by', 'disk', 'path', 'original_name', 'mime_type', 'size_bytes'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Return evidence records are immutable.'));
        static::deleting(fn () => throw new LogicException('Return evidence records are immutable.'));
    }

    public function customerReturn(): BelongsTo
    {
        return $this->belongsTo(CustomerReturn::class, 'return_id');
    }
}
