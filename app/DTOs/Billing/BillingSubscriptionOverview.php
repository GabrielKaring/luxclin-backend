<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

use App\Enums\BillingInterval;
use App\Enums\ClinicAccessStatus;
use App\Enums\PlanCode;
use App\Models\BillingCheckout;
use App\Services\Billing\ScheduledPlanChange;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

readonly class BillingSubscriptionOverview
{
    public function __construct(
        public PlanCode $plan,
        public ?BillingInterval $interval,
        public ClinicAccessStatus $status,
        public ?CarbonInterface $currentPeriodEnd,
        public bool $cancelAtPeriodEnd,
        public ?ScheduledPlanChange $scheduledChange,
        public ?BillingCheckout $pendingCheckout,
        public Collection $payments,
    ) {}
}
