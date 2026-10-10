<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

use App\Enums\BillingInterval;
use App\Enums\PlanCode;

readonly class ManualSubscriptionGrant
{
    public function __construct(
        public PlanCode $plan,
        public ?BillingInterval $interval,
        public ?string $untilDate,
    ) {}
}
