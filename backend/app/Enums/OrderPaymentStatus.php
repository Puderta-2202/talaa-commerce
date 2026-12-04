<?php

namespace App\Enums;

enum OrderPaymentStatus: string
{
    case UNPAID = 'unpaid';
    case PENDING = 'pending';
    case PROCESSING = 'processing';
    case PAID = 'paid';
    case FAILED = 'failed';
    case EXPIRED = 'expired';
    case CANCELLED = 'cancelled';
    case PARTIALLY_REFUNDED = 'partially_refunded';
    case REFUNDED = 'refunded';

    public function label(): string
    {
        return match ($this) {
            self::UNPAID => 'Belum Dibayar',
            self::PENDING => 'Menunggu Pembayaran',
            self::PROCESSING => 'Pembayaran Sedang Diproses',
            self::PAID => 'Sudah Dibayar',
            self::FAILED => 'Pembayaran Gagal',
            self::EXPIRED => 'Pembayaran Kedaluwarsa',
            self::CANCELLED => 'Pembayaran Dibatalkan',
            self::PARTIALLY_REFUNDED => 'Pengembalian Sebagian',
            self::REFUNDED => 'Pengembalian Penuh',
        };
    }

    public function isPaid(): bool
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
}
