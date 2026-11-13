<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

use App\Enums\BillingInterval;
use App\Enums\PlanCode;

readonly class RequestedGatewayPlanChange
{
    public function __construct(
        public ?string $subscriptionId,
        public PlanCode $plan,
        public BillingInterval $interval,
    ) {}
}
