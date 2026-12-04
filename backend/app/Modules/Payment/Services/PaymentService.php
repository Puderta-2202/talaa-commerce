<?php

namespace App\Modules\Payment\Services;

use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionStatus;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\PaymentTransaction;
use App\Models\Store;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Settlement\Services\SettlementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function __construct(
        private readonly SettlementService $settlements
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Number Generators
    |--------------------------------------------------------------------------
    */

    private function generatePaymentNumber(): string
    {
        do {
            $number = 'PAY-'.now()->format('YmdHis')
                .'-'.Str::upper(Str::random(8));
        } while (Payment::where('payment_number', $number)->exists());

        return $number;
    }

    private function generateTransactionNumber(): string
    {
        do {
            $number = 'TRX-'.now()->format('YmdHis')
                .'-'.Str::upper(Str::random(8));
        } while (
            PaymentTransaction::where('transaction_number', $number)->exists()
        );

        return $number;
    }

    /*
    |--------------------------------------------------------------------------
    | Payment Method Validation
    |--------------------------------------------------------------------------
    */

    private function getActivePaymentMethod(
        PaymentMethod $paymentMethod
    ): PaymentMethod {
        $method = PaymentMethod::query()
            ->lockForUpdate()
            ->findOrFail($paymentMethod->id);

        if (! $method->is_active) {
            throw ValidationException::withMessages([
                'payment_method' => 'Metode pembayaran tidak aktif.',
            ]);
        }

        return $method;
    }

    private function ensureOnlinePayment(Payment $payment): void
    {
        if ($payment->order_group_id === null || $payment->order_id !== null) {
            throw ValidationException::withMessages([
                'payment' => 'Operasi ini hanya berlaku untuk pembayaran online checkout.',
            ]);
        }

        $paymentMethod = PaymentMethod::query()
            ->findOrFail($payment->payment_method_id);

        if ($paymentMethod->code === 'cod') {
            throw ValidationException::withMessages([
                'payment_method' => 'Pembayaran COD tidak menggunakan proses payment gateway.',
            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Order Group Payment
    |--------------------------------------------------------------------------
    */

    public function createPaymentForOrderGroup(
        OrderGroup $orderGroup,
        PaymentMethod $paymentMethod,
        ?int $expiryMinutes = 60
    ): Payment {
        if ($expiryMinutes !== null && $expiryMinutes <= 0) {
            throw ValidationException::withMessages([
                'expiry_minutes' => 'Durasi pembayaran harus lebih besar dari nol.',
            ]);
        }

        return DB::transaction(function () use (
            $orderGroup,
            $paymentMethod,
            $expiryMinutes
        ) {
            $orderGroup = OrderGroup::query()
                ->lockForUpdate()
                ->findOrFail($orderGroup->id);

            if ($orderGroup->pricing_status !== 'finalized') {
                throw ValidationException::withMessages([
                    'order_group' => 'Payment cannot be created until order pricing is finalized.',
                ]);
            }

            $paymentMethod = $this->getActivePaymentMethod($paymentMethod);

            if ($paymentMethod->code === 'cod') {
                throw ValidationException::withMessages([
                    'payment_method' => 'COD harus dibuat melalui pembayaran per pesanan.',
                ]);
            }

            if ($orderGroup->payment_status !== OrderPaymentStatus::UNPAID) {
                throw ValidationException::withMessages([
                    'payment' => 'Checkout ini tidak tersedia untuk pembayaran baru.',
                ]);
            }

            $orders = $orderGroup->orders()
                ->lockForUpdate()
                ->get();

            if ($orders->isEmpty()) {
                throw ValidationException::withMessages([
                    'order_group' => 'Checkout belum memiliki pesanan.',
                ]);
            }

            foreach ($orders as $order) {
                if ($order->payment_status !== OrderPaymentStatus::UNPAID) {
                    throw ValidationException::withMessages([
                        'order_group' => 'Terdapat pesanan yang sudah memiliki status pembayaran berbeda.',
                    ]);
                }
            }

            if ($orderGroup->grand_total <= 0) {
                throw ValidationException::withMessages([
                    'amount' => 'Total pembayaran harus lebih besar dari nol.',
                ]);
            }

            if (
                Payment::query()
                    ->where('order_group_id', $orderGroup->id)
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'payment' => 'Pembayaran untuk checkout ini sudah dibuat.',
                ]);
            }

            $payment = Payment::create([
                'order_group_id' => $orderGroup->id,
                'payment_method_id' => $paymentMethod->id,
                'payment_number' => $this->generatePaymentNumber(),
                'amount' => $orderGroup->grand_total,
                'currency' => 'IDR',
                'status' => PaymentStatus::PENDING,
                'expires_at' => $expiryMinutes !== null
                    ? now()->addMinutes($expiryMinutes)
                    : null,
            ]);

            $orderGroup->update([
                'payment_status' => OrderPaymentStatus::PENDING,
                'payment_method' => $paymentMethod->code,
            ]);

            $orderGroup->orders()->update([
                'payment_status' => OrderPaymentStatus::PENDING->value,
                'payment_method' => $paymentMethod->code,
            ]);

            return $payment->load([
                'paymentMethod',
                'orderGroup',
            ]);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Payment Transaction / Retry
    |--------------------------------------------------------------------------
    */

    public function createPendingTransaction(
        Payment $payment,
        array $requestPayload = [],
        int $expiryMinutes = 60,
        ?string $idempotencyKey = null,
        ?string $requestHash = null
    ): PaymentTransaction {
        if ($expiryMinutes <= 0) {
            throw ValidationException::withMessages([
                'expiry_minutes' => 'Durasi pembayaran harus lebih besar dari nol.',
            ]);
        }

        return DB::transaction(function () use (
            $payment,
            $requestPayload,
            $expiryMinutes,
            $idempotencyKey,
            $requestHash
        ) {
            $payment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($payment->id);

            $this->ensureOnlinePayment($payment);

            $paymentMethod = PaymentMethod::query()
                ->lockForUpdate()
                ->findOrFail($payment->payment_method_id);

            if (! $paymentMethod->is_active) {
                throw ValidationException::withMessages([
                    'payment_method' => 'Metode pembayaran tidak aktif.',
                ]);
            }

            if (! in_array($payment->status, [
                PaymentStatus::PENDING,
                PaymentStatus::PROCESSING,
                PaymentStatus::FAILED,
                PaymentStatus::EXPIRED,
            ], true)) {
                throw ValidationException::withMessages([
                    'payment' => 'Pembayaran tidak dapat dicoba kembali.',
                ]);
            }

            $hasPendingTransaction = $payment->transactions()
                ->whereIn('status', [
                    PaymentTransactionStatus::PENDING->value,
                    PaymentTransactionStatus::PROCESSING->value,
                ])
                ->exists();

            if ($hasPendingTransaction) {
                throw ValidationException::withMessages([
                    'payment' => 'Masih ada transaksi pembayaran yang sedang diproses.',
                ]);
            }

            if (
                $payment->status === PaymentStatus::PENDING &&
                $payment->expires_at !== null &&
                $payment->expires_at->isPast()
            ) {
                throw ValidationException::withMessages([
                    'payment' => 'Batas waktu pembayaran telah berakhir.',
                ]);
            }

            if ($payment->status !== PaymentStatus::PENDING) {
                $payment->update([
                    'status' => PaymentStatus::PENDING,
                    'expires_at' => now()->addMinutes($expiryMinutes),
                    'paid_at' => null,
                ]);

                $this->syncOrderGroupPaymentStatus(
                    $payment,
                    OrderPaymentStatus::PENDING
                );
            }

            return PaymentTransaction::create([
                'payment_id' => $payment->id,
                'transaction_number' => $this->generateTransactionNumber(),
                'idempotency_key' => $idempotencyKey ?? (string) Str::uuid(),
                'request_hash' => $requestHash,
                'type' => 'payment',
                'status' => PaymentTransactionStatus::PENDING,
                'amount' => $payment->amount,
                'request_payload' => $requestPayload,
            ]);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | COD Payment
    |--------------------------------------------------------------------------
    */
    public function createCodPayment(
        Order $order,
        PaymentMethod $paymentMethod
    ): Payment {
        return DB::transaction(function () use ($order, $paymentMethod) {
            $order = Order::query()
                ->lockForUpdate()
                ->findOrFail($order->id);

            $orderGroup = OrderGroup::query()
                ->lockForUpdate()
                ->findOrFail($order->order_group_id);

            if ($orderGroup->pricing_status !== 'finalized') {
                throw ValidationException::withMessages([
                    'order' => 'COD payment cannot be created until order pricing is finalized.',
                ]);
            }

            $paymentMethod = $this->getActivePaymentMethod($paymentMethod);

            if ($paymentMethod->code !== 'cod') {
                throw ValidationException::withMessages([
                    'payment_method' => 'Metode pembayaran harus COD.',
                ]);
            }

            if ($order->payment_status !== OrderPaymentStatus::UNPAID) {
                throw ValidationException::withMessages([
                    'payment' => 'Pesanan ini tidak tersedia untuk pembayaran COD.',
                ]);
            }

            if ($order->grand_total <= 0) {
                throw ValidationException::withMessages([
                    'amount' => 'Total pembayaran harus lebih besar dari nol.',
                ]);
            }

            if (
                Payment::query()
                    ->where('order_id', $order->id)
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'payment' => 'Pembayaran untuk pesanan ini sudah dibuat.',
                ]);
            }

            if (
                Payment::query()
                    ->where('order_group_id', $order->order_group_id)
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'payment' => 'Checkout ini sudah menggunakan pembayaran online.',
                ]);
            }

            $payment = Payment::create([
                'order_id' => $order->id,
                'payment_method_id' => $paymentMethod->id,
                'payment_number' => $this->generatePaymentNumber(),
                'amount' => $order->grand_total,
                'currency' => 'IDR',
                'status' => PaymentStatus::PENDING,
                'expires_at' => null,
            ]);

            $order->update([
                'payment_status' => OrderPaymentStatus::PENDING,
                'payment_method' => $paymentMethod->code,
            ]);

            return $payment->load([
                'paymentMethod',
                'order',
            ]);
        });
    }

    /**
     * Record COD collection when the package is delivered.
     */
    public function processCodCollection(
        Payment $payment,
        array $collectionDetails = []
    ): Payment {
        return DB::transaction(function () use (
            $payment,
            $collectionDetails
        ) {
            $payment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($payment->id);

            if ($payment->order_id === null || $payment->order_group_id !== null) {
                throw ValidationException::withMessages([
                    'payment' => 'Pembayaran ini bukan pembayaran COD per pesanan.',
                ]);
            }

            $paymentMethod = PaymentMethod::query()
                ->findOrFail($payment->payment_method_id);

            if ($paymentMethod->code !== 'cod') {
                throw ValidationException::withMessages([
                    'payment_method' => 'Metode pembayaran bukan COD.',
                ]);
            }

            if ($payment->status !== PaymentStatus::PENDING) {
                throw ValidationException::withMessages([
                    'payment' => 'Pembayaran COD tidak lagi berstatus pending.',
                ]);
            }

            $orderMetadata = Order::query()
                ->whereKey($payment->order_id)
                ->firstOrFail(['id', 'store_id']);
            Store::query()
                ->lockForUpdate()
                ->findOrFail($orderMetadata->store_id);
            $order = Order::query()
                ->lockForUpdate()
                ->findOrFail($orderMetadata->id);

            if ($order->status !== 'delivered') {
                throw ValidationException::withMessages([
                    'order' => 'Pembayaran COD hanya dapat dicatat setelah pesanan diterima.',
                ]);
            }

            $transaction = PaymentTransaction::create([
                'payment_id' => $payment->id,
                'transaction_number' => $this->generateTransactionNumber(),
                'idempotency_key' => (string) Str::uuid(),
                'type' => 'cod_collection',
                'status' => PaymentTransactionStatus::SUCCESS,
                'amount' => $payment->amount,
                'request_payload' => $collectionDetails,
                'response_payload' => [
                    'collected_at' => now()->toISOString(),
                ],
                'processed_at' => now(),
            ]);

            $payment->update([
                'status' => PaymentStatus::PAID,
                'paid_at' => now(),
            ]);

            $order->update([
                'payment_status' => OrderPaymentStatus::PAID,
            ]);

            $orderGroup = OrderGroup::query()
                ->lockForUpdate()
                ->findOrFail($order->order_group_id);

            $activeOrders = $orderGroup->orders()
                ->where('status', '!=', OrderStatus::CANCELLED->value);
            $allOrdersPaid = $activeOrders->exists()
                && ! $activeOrders
                    ->where(
                        'payment_status',
                        '!=',
                        OrderPaymentStatus::PAID->value
                    )
                    ->exists();

            if ($allOrdersPaid) {
                $orderGroup->update([
                    'payment_status' => OrderPaymentStatus::PAID,
                    'paid_at' => now(),
                ]);
            }

            $this->settlements->recordPaidOrderEarnings($order);

            // return $payment->fresh([
            //     'paymentMethod',
            //     'order',
            //     'transactions',
            // ]);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Successful Online Payment Callback
    |--------------------------------------------------------------------------
    */

    public function processSuccessfulPayment(
        Payment $payment,
        PaymentTransaction $transaction,
        string|int|float $providerAmount,
        string $providerCurrency,
        ?string $providerTransactionId = null,
        array $responsePayload = []
    ): Payment {
        return DB::transaction(function () use (
            $payment,
            $transaction,
            $providerAmount,
            $providerCurrency,
            $providerTransactionId,
            $responsePayload
        ) {
            $orderGroupId = Payment::query()->whereKey($payment->id)->value('order_group_id');
            if ($orderGroupId !== null) {
                OrderGroup::query()->lockForUpdate()->findOrFail($orderGroupId);
            }
            $payment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($payment->id);

            $transaction = PaymentTransaction::query()
                ->lockForUpdate()
                ->findOrFail($transaction->id);

            if ($transaction->payment_id !== $payment->id) {
                throw ValidationException::withMessages([
                    'transaction' => 'Transaksi tidak sesuai dengan pembayaran.',
                ]);
            }

            $this->ensureOnlinePayment($payment);

            if (
                $this->toMinorUnits($providerAmount) !==
                $this->toMinorUnits($payment->amount)
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'Nominal callback tidak sesuai dengan pembayaran.',
                ]);
            }

            if (strtoupper($providerCurrency) !== strtoupper($payment->currency)) {
                throw ValidationException::withMessages([
                    'currency' => 'Mata uang callback tidak sesuai dengan pembayaran.',
                ]);
            }

            if ($transaction->status === PaymentTransactionStatus::SUCCESS) {
                return $payment->fresh([
                    'orderGroup',
                    'paymentMethod',
                    'transactions',
                ]);
            }

            if (! in_array($payment->status, [
                PaymentStatus::PENDING,
                PaymentStatus::PROCESSING,
            ], true)) {
                throw ValidationException::withMessages([
                    'payment' => 'Status pembayaran tidak memungkinkan penyelesaian transaksi.',
                ]);
            }

            if (! in_array($transaction->status, [
                PaymentTransactionStatus::PENDING,
                PaymentTransactionStatus::PROCESSING,
            ], true)) {
                throw ValidationException::withMessages([
                    'transaction' => 'Status transaksi tidak memungkinkan penyelesaian.',
                ]);
            }

            if (
                $this->toMinorUnits($transaction->amount) !==
                $this->toMinorUnits($payment->amount)
            ) {
                throw ValidationException::withMessages([
                    'transaction' => 'Nominal transaksi tidak sesuai dengan pembayaran.',
                ]);
            }

            $orderGroup = OrderGroup::query()
                ->lockForUpdate()
                ->findOrFail($payment->order_group_id);
            $storeIds = $orderGroup->orders()->distinct()->orderBy('store_id')->pluck('store_id');
            Store::query()
                ->whereIn('id', $storeIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);

            $transaction->update([
                'provider_transaction_id' => $providerTransactionId,
                'status' => PaymentTransactionStatus::SUCCESS,
                'response_payload' => $responsePayload,
                'processed_at' => now(),
            ]);

            // Cancel other pending attempts to prevent duplicate collection.
            $payment->transactions()
                ->where('id', '!=', $transaction->id)
                ->whereIn('status', [
                    PaymentTransactionStatus::PENDING->value,
                    PaymentTransactionStatus::PROCESSING->value,
                ])
                ->update([
                    'status' => PaymentTransactionStatus::CANCELLED->value,
                    'processed_at' => now(),
                ]);

            $payment->update([
                'status' => PaymentStatus::PAID,
                'payment_reference' => $providerTransactionId,
                'paid_at' => now(),
            ]);

            $orderGroup->update([
                'payment_status' => OrderPaymentStatus::PAID,
                'paid_at' => now(),
                'payment_reference' => $providerTransactionId,
            ]);

            $orderGroup->orders()->update([
                'payment_status' => OrderPaymentStatus::PAID->value,
            ]);
            foreach ($orderGroup->orders()->get() as $order) {
                $this->settlements->recordPaidOrderEarnings($order);
            }

            return $payment->fresh([
                'orderGroup',
                'paymentMethod',
                'transactions',
            ]);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Failed Payment Callback
    |--------------------------------------------------------------------------
    */

    public function processFailedPayment(
        Payment $payment,
        PaymentTransaction $transaction,
        array $responsePayload = []
    ): Payment {
        return DB::transaction(function () use (
            $payment,
            $transaction,
            $responsePayload
        ) {
            $orderGroupId = Payment::query()->whereKey($payment->id)->value('order_group_id');
            if ($orderGroupId !== null) {
                OrderGroup::query()->lockForUpdate()->findOrFail($orderGroupId);
            }
            $payment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($payment->id);

            $transaction = PaymentTransaction::query()
                ->lockForUpdate()
                ->findOrFail($transaction->id);

            if ($transaction->payment_id !== $payment->id) {
                throw ValidationException::withMessages([
                    'transaction' => 'Transaksi tidak sesuai dengan pembayaran.',
                ]);
            }

            $this->ensureOnlinePayment($payment);

            if ($payment->status === PaymentStatus::FAILED
                && $transaction->status === PaymentTransactionStatus::FAILED) {
                return $payment->fresh(['orderGroup', 'paymentMethod', 'transactions']);
            }

            if (! in_array($payment->status, [
                PaymentStatus::PENDING,
                PaymentStatus::PROCESSING,
            ], true)) {
                throw ValidationException::withMessages([
                    'payment' => 'Pembayaran tidak lagi berstatus pending.',
                ]);
            }

            if (! in_array($transaction->status, [
                PaymentTransactionStatus::PENDING,
                PaymentTransactionStatus::PROCESSING,
            ], true)) {
                throw ValidationException::withMessages([
                    'transaction' => 'Transaksi tidak lagi berstatus pending.',
                ]);
            }

            $transaction->update([
                'status' => PaymentTransactionStatus::FAILED,
                'response_payload' => $responsePayload,
                'processed_at' => now(),
            ]);

            $hasPendingTransaction = $payment->transactions()
                ->whereIn('status', [
                    PaymentTransactionStatus::PENDING->value,
                    PaymentTransactionStatus::PROCESSING->value,
                ])
                ->exists();

            if (! $hasPendingTransaction) {
                $payment->update([
                    'status' => PaymentStatus::FAILED,
                ]);

                $this->syncOrderGroupPaymentStatus(
                    $payment,
                    OrderPaymentStatus::FAILED
                );
            }

            return $payment->fresh([
                'orderGroup',
                'paymentMethod',
                'transactions',
            ]);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Expired Payment
    |--------------------------------------------------------------------------
    */

    public function processExpiredPayment(
        Payment $payment,
        PaymentTransaction $transaction
    ): Payment {
        return DB::transaction(function () use ($payment, $transaction) {
            $orderGroupId = Payment::query()->whereKey($payment->id)->value('order_group_id');
            if ($orderGroupId !== null) {
                OrderGroup::query()->lockForUpdate()->findOrFail($orderGroupId);
            }
            $payment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($payment->id);

            $transaction = PaymentTransaction::query()
                ->lockForUpdate()
                ->findOrFail($transaction->id);

            if ($transaction->payment_id !== $payment->id) {
                throw ValidationException::withMessages([
                    'transaction' => 'Transaksi tidak sesuai dengan pembayaran.',
                ]);
            }

            $this->ensureOnlinePayment($payment);

            if ($payment->status === PaymentStatus::EXPIRED
                && $transaction->status === PaymentTransactionStatus::EXPIRED) {
                return $payment->fresh(['orderGroup', 'paymentMethod', 'transactions']);
            }

            if (! in_array($payment->status, [
                PaymentStatus::PENDING,
                PaymentStatus::PROCESSING,
            ], true)) {
                throw ValidationException::withMessages([
                    'payment' => 'Pembayaran tidak lagi berstatus pending.',
                ]);
            }

            if (! in_array($transaction->status, [
                PaymentTransactionStatus::PENDING,
                PaymentTransactionStatus::PROCESSING,
            ], true)) {
                throw ValidationException::withMessages([
                    'transaction' => 'Transaksi tidak lagi berstatus pending.',
                ]);
            }

            if (
                $payment->expires_at === null ||
                $payment->expires_at->isFuture()
            ) {
                throw ValidationException::withMessages([
                    'payment' => 'Pembayaran belum melewati batas waktu.',
                ]);
            }

            $transaction->update([
                'status' => PaymentTransactionStatus::EXPIRED,
                'processed_at' => now(),
            ]);

            $hasPendingTransaction = $payment->transactions()
                ->whereIn('status', [
                    PaymentTransactionStatus::PENDING->value,
                    PaymentTransactionStatus::PROCESSING->value,
                ])
                ->exists();

            if (! $hasPendingTransaction) {
                $payment->update([
                    'status' => PaymentStatus::EXPIRED,
                ]);

                $this->syncOrderGroupPaymentStatus(
                    $payment,
                    OrderPaymentStatus::EXPIRED
                );
                $this->cancelExpiredOrderGroup($payment);
            }

            return $payment->fresh([
                'orderGroup',
                'paymentMethod',
                'transactions',
            ]);
        });
    }

    public function processCancelledPayment(
        Payment $payment,
        PaymentTransaction $transaction
    ): Payment {
        return DB::transaction(function () use ($payment, $transaction): Payment {
            $orderGroupId = Payment::query()->whereKey($payment->id)->value('order_group_id');
            if ($orderGroupId !== null) {
                OrderGroup::query()->lockForUpdate()->findOrFail($orderGroupId);
            }
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $transaction = PaymentTransaction::query()->lockForUpdate()->findOrFail($transaction->id);

            if ($transaction->payment_id !== $payment->id) {
                throw ValidationException::withMessages([
                    'transaction' => 'Transaction does not belong to this payment.',
                ]);
            }

            if ($payment->status === PaymentStatus::CANCELLED
                && $transaction->status === PaymentTransactionStatus::CANCELLED) {
                return $payment->fresh(['orderGroup', 'transactions']);
            }

            if (! in_array($payment->status, [
                PaymentStatus::PENDING,
                PaymentStatus::PROCESSING,
            ], true) || ! in_array($transaction->status, [
                PaymentTransactionStatus::PENDING,
                PaymentTransactionStatus::PROCESSING,
            ], true)) {
                throw ValidationException::withMessages([
                    'payment' => 'Payment cannot transition to cancelled from its current state.',
                ]);
            }

            $transaction->update([
                'status' => PaymentTransactionStatus::CANCELLED,
                'processed_at' => now(),
            ]);
            $payment->transactions()
                ->where('id', '!=', $transaction->id)
                ->whereIn('status', [
                    PaymentTransactionStatus::PENDING->value,
                    PaymentTransactionStatus::PROCESSING->value,
                ])
                ->update([
                    'status' => PaymentTransactionStatus::CANCELLED->value,
                    'processed_at' => now(),
                ]);
            $payment->update(['status' => PaymentStatus::CANCELLED]);
            $this->syncOrderGroupPaymentStatus($payment, OrderPaymentStatus::CANCELLED);
            $this->cancelExpiredOrderGroup($payment);

            return $payment->fresh(['orderGroup', 'transactions']);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private function syncOrderGroupPaymentStatus(
        Payment $payment,
        OrderPaymentStatus $status
    ): void {
        if ($payment->order_group_id !== null) {
            OrderGroup::query()
                ->whereKey($payment->order_group_id)
                ->update([
                    'payment_status' => $status->value,
                ]);

            Order::query()
                ->where('order_group_id', $payment->order_group_id)
                ->update([
                    'payment_status' => $status->value,
                ]);
        } elseif ($payment->order_id !== null) {
            Order::query()
                ->whereKey($payment->order_id)
                ->update([
                    'payment_status' => $status->value,
                ]);
        }
    }

    private function cancelExpiredOrderGroup(Payment $payment): void
    {
        if ($payment->order_group_id === null) {
            return;
        }

        $group = OrderGroup::query()
            ->lockForUpdate()
            ->findOrFail($payment->order_group_id);
        $orders = $group->orders()->orderBy('id')->lockForUpdate()->get();

        foreach ($orders as $order) {
            if ($order->status !== OrderStatus::CANCELLED) {
                $order->update(['status' => OrderStatus::CANCELLED]);
            }

            $reservations = InventoryMovement::query()
                ->where('reference_type', 'order')
                ->where('reference_id', $order->id)
                ->where('type', 'reservation')
                ->orderBy('inventory_id')
                ->get()
                ->groupBy('inventory_id');

            foreach ($reservations as $inventoryId => $movements) {
                $reserved = (int) $movements->sum('quantity');
                $released = (int) InventoryMovement::query()
                    ->where('reference_type', 'order')
                    ->where('reference_id', $order->id)
                    ->where('inventory_id', $inventoryId)
                    ->where('type', 'release')
                    ->sum('quantity');
                $remaining = $reserved - $released;

                if ($remaining > 0) {
                    app(InventoryService::class)->releaseStock(
                        (int) $inventoryId,
                        $remaining,
                        'Release reservation for expired payment '.$payment->payment_number,
                        null,
                        'order',
                        (int) $order->id
                    );
                }
            }
        }

        $group->update(['status' => OrderStatus::CANCELLED]);
    }

    /**
     * Convert a monetary amount to integer minor units (cents).
     */
    private function toMinorUnits(string|int|float $amount): int
    {
        $amount = trim((string) $amount);

        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $amount)) {
            throw ValidationException::withMessages([
                'amount' => 'Format nominal pembayaran tidak valid.',
            ]);
        }

        [$whole, $fraction] = array_pad(
            explode('.', $amount, 2),
            2,
            '0'
        );

        return ((int) $whole * 100)
            + (int) str_pad($fraction, 2, '0');
    }
}
