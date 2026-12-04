<?php

namespace App\Modules\Payment\Gateways;

use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class PaymentGatewayRegistry
{
    /** @var Collection<string, PaymentGatewayAdapter> */
    private Collection $adapters;

    public function __construct()
    {
        $this->adapters = collect();
    }

    public function register(PaymentGatewayAdapter $adapter): void
    {
        $this->adapters->put(strtolower($adapter->provider()), $adapter);
    }

    public function forProvider(?string $provider): PaymentGatewayAdapter
    {
        $adapter = $provider === null
            ? null
            : $this->adapters->get(strtolower($provider));

        if ($adapter === null) {
            throw new ServiceUnavailableHttpException(
                null,
                'No payment gateway adapter is configured for this provider.'
            );
        }

        return $adapter;
    }
}
