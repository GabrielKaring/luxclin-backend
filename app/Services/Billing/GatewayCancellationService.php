<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Services\Billing\Contracts\PaymentGatewayInterface;

class GatewayCancellationService
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
    ) {}

    public function cancelIfActive(string $gatewaySubscriptionId): bool
    {
        if ($this->gateway->subscription($gatewaySubscriptionId)?->active !== true) {
            return false;
        }

        $this->gateway->cancelSubscription($gatewaySubscriptionId);

        return true;
    }
}
