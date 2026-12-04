<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class DisputeEvidence extends Model
{
    protected $hidden = ['disk', 'path'];

    protected $fillable = ['dispute_id', 'uploaded_by', 'disk', 'path', 'original_name', 'mime_type', 'size_bytes'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Dispute evidence records are immutable.'));
        static::deleting(fn () => throw new LogicException('Dispute evidence records are immutable.'));
    }

    public function dispute(): BelongsTo
    {
        return $this->belongsTo(Dispute::class);
    }
}
