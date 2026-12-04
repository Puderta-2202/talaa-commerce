<?php

namespace Tests\Fakes;

use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentTransaction;
use App\Modules\Payment\Gateways\PaymentGatewayAdapter;
use Illuminate\Http\Request;

class FakePaymentGatewayAdapter implements PaymentGatewayAdapter
{
    public function __construct(private readonly bool $failInitialization = false) {}

    public function provider(): string
    {
        return 'test-gateway';
    }

    public function createPayment(
        Payment $payment,
        PaymentTransaction $transaction,
        string $idempotencyKey
    ): array {
        if ($this->failInitialization) {
            throw new \RuntimeException('Simulated gateway connection failure.');
        }

        return [
            'provider_transaction_id' => 'provider-'.$transaction->transaction_number,
            'status' => 'pending',
            'public_data' => ['redirect_url' => 'https://gateway.test/pay'],
        ];
    }

    public function checkPaymentStatus(PaymentTransaction $transaction): array
    {
        return [
            'provider_transaction_id' => $transaction->provider_transaction_id,
            'status' => 'pending',
            'amount' => $transaction->amount,
            'currency' => 'IDR',
        ];
    }

    public function verifyWebhook(Request $request): bool
    {
        $provided = (string) $request->header('X-Test-Signature');
        $expected = hash_hmac('sha256', $request->getContent(), 'test-secret');

        return hash_equals($expected, $provided);
    }

    public function parseWebhook(Request $request): array
    {
        return $request->all();
    }

    public function cancelPayment(PaymentTransaction $transaction): array
    {
        return ['status' => 'accepted'];
    }

    public function refundPayment(PaymentRefund $refund, string $idempotencyKey): array
    {
        return ['status' => 'processing', 'provider_refund_id' => 'refund-'.$refund->refund_number];
    }
}
