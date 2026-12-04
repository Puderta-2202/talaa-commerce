<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SellerPayout extends Model
{
    protected $fillable = [
        'store_id',
        'requested_by',
        'reviewed_by',
        'processed_by',
        'idempotency_key',
        'request_hash',
        'amount_minor',
        'status',
        'bank_code',
        'bank_name',
        'account_holder_name',
        'account_number',
        'rejection_reason',
        'failure_reason',
        'transfer_reference',
        'completion_evidence',
        'requested_at',
        'approved_at',
        'processed_at',
        'completed_at',
    ];

    protected $hidden = [
        'account_holder_name',
        'account_number',
        'request_hash',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'account_holder_name' => 'encrypted',
            'account_number' => 'encrypted',
            'requested_at' => 'datetime',
            'approved_at' => 'datetime',
            'processed_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function processor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(SellerPayoutEvent::class, 'payout_id')->orderBy('id');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(SellerLedgerEntry::class, 'payout_id')->orderBy('id');
    }

    public function maskedAccountNumber(): ?string
    {
        if (! $this->account_number) {
            return null;
        }

        return str_repeat('*', max(strlen($this->account_number) - 4, 0))
            .substr($this->account_number, -4);
    }

    public function maskedAccountHolderName(): ?string
    {
        if (! $this->account_holder_name) {
            return null;
        }

        $parts = preg_split('/\s+/', trim($this->account_holder_name)) ?: [];

        return collect($parts)
            ->map(fn (string $part): string => mb_substr($part, 0, 1).str_repeat('*', max(mb_strlen($part) - 1, 0)))
            ->implode(' ');
    }
}
