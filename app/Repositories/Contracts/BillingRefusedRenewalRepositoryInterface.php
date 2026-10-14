<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

interface BillingRefusedRenewalRepositoryInterface
{
    public function record(string $clinicId, string $clinicSubscriptionId, string $gatewayCheckoutId): void;

    public function countUnpaidOfSubscription(string $clinicSubscriptionId): int;
}
