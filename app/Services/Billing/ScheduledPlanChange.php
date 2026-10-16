<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\BillingInterval;
use App\Enums\PlanCode;
use Carbon\CarbonInterface;

final readonly class ScheduledPlanChange
{
    public function __construct(
        public PlanCode $plan,
        public ?BillingInterval $interval,
        public CarbonInterface $effectiveAt,
    ) {}
}
