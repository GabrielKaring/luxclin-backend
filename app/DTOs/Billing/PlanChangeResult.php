<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

use App\Models\BillingCheckout;
use App\Services\Billing\ScheduledPlanChange;

readonly class PlanChangeResult
{
    public function __construct(
        public ?BillingCheckout $checkout = null,
        public ?ScheduledPlanChange $scheduledChange = null,
        public array $lostModules = [],
    ) {}
}
