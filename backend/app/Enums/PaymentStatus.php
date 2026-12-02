<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case PENDING = 'pending';
    case PAID = 'paid';
    case FAILED = 'failed';
    case EXPIRED = 'expired';
    case PARTIALLY_REFUNDED = 'partially_refunded';
    case REFUNDED = 'refunded';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Menunggu Pembayaran',
            self::PAID => 'Berhasil Dibayar',
            self::FAILED => 'Gagal',
            self::EXPIRED => 'Kedaluwarsa',
            self::PARTIALLY_REFUNDED => 'Dikembalikan Sebagian',
            self::REFUNDED => 'Dikembalikan Penuh',
        };
    }

    public function isSuccessful(): bool
    {
        return $this === self::PAID;
    }

    public function isRefunded(): bool
    {
        return in_array($this, [
            self::PARTIALLY_REFUNDED,
            self::REFUNDED,
        ], true);
    }

    public function canBeRetried(): bool
    {
        return in_array($this, [
            self::PENDING,
            self::FAILED,
            self::EXPIRED,
        ], true);
    }
}
