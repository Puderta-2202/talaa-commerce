<?php

namespace App\Console\Commands;

use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Models\Payment;
use App\Modules\Payment\Services\PaymentService;
use Illuminate\Console\Command;

class ExpirePendingPayments extends Command
{
    protected $signature = 'payments:expire';

    protected $description = 'Expire overdue online payments and release unpaid order reservations.';

    public function handle(PaymentService $paymentService): int
    {
        Payment::query()
            ->whereNotNull('order_group_id')
            ->whereIn('status', [
                PaymentStatus::PENDING->value,
                PaymentStatus::PROCESSING->value,
            ])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->whereHas('transactions', fn ($query) => $query->whereIn('status', [
                PaymentTransactionStatus::PENDING->value,
                PaymentTransactionStatus::PROCESSING->value,
            ]))
            ->with(['transactions' => fn ($query) => $query->whereIn('status', [
                PaymentTransactionStatus::PENDING->value,
                PaymentTransactionStatus::PROCESSING->value,
            ])])
            ->orderBy('id')
            ->chunkById(100, function ($batch) use ($paymentService): void {
                foreach ($batch as $payment) {
                    foreach ($payment->transactions as $transaction) {
                        $paymentService->processExpiredPayment($payment, $transaction);
                    }
                }
            });

        return self::SUCCESS;
    }
}
