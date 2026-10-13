<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\BillingInterval;
use App\Enums\PlanCode;
use App\Enums\PlanSource;

final readonly class EffectivePlan
{
    public function __construct(
        public PlanCode $code,
        public ?BillingInterval $interval,
        public ?PlanSource $source,
        public array $modules,
        public bool $founder,
        public ?ScheduledPlanChange $scheduledChange,
        public ?PlanCode $recommended,
    ) {}
}
