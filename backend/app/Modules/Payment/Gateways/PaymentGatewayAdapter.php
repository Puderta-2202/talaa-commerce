<?php

namespace App\Modules\Payment\Gateways;

use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentTransaction;
use Illuminate\Http\Request;

interface PaymentGatewayAdapter
{
    public function provider(): string;

    /** @return array{provider_transaction_id: string, status: string, public_data?: array, expires_at?: string|null} */
    public function createPayment(
        Payment $payment,
        PaymentTransaction $transaction,
        string $idempotencyKey
    ): array;

    /** @return array{status: string, amount: string, currency: string, provider_transaction_id?: string} */
    public function checkPaymentStatus(PaymentTransaction $transaction): array;

    public function verifyWebhook(Request $request): bool;

    /**
     * Payment events must include payment_number/provider_transaction_id/status/amount/currency.
     * Refund events must include refund_number/provider_refund_id/status/amount/currency.
     *
     * @return array<string, mixed>
     */
    public function parseWebhook(Request $request): array;

    public function cancelPayment(PaymentTransaction $transaction): array;

    public function refundPayment(PaymentRefund $refund, string $idempotencyKey): array;
}
