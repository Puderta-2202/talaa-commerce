<?php

namespace App\Enums;

enum PaymentRefundStatus: string
{
    case PENDING = 'pending';
    case PROCESSING = 'processing';
    case SUCCESS = 'success';
    case REVERSED = 'reversed';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Menunggu Proses',
            self::PROCESSING => 'Sedang Diproses',
            self::SUCCESS => 'Berhasil',
            self::REVERSED => 'Dibatalkan oleh penyedia pembayaran',
            self::FAILED => 'Gagal',
            self::CANCELLED => 'Dibatalkan',
        };
    }

    public function isSuccessful(): bool
    {
        return $this === self::SUCCESS;
    }

    public function isFinal(): bool
    {
        return in_array($this, [
            self::SUCCESS,
            self::REVERSED,
            self::FAILED,
            self::CANCELLED,
        ], true);
    }
}
