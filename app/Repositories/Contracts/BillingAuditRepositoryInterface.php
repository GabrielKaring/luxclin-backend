<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\ClinicAccessStatus;
use App\Models\Clinic;
use App\Models\ClinicSubscription;

interface BillingAuditRepositoryInterface
{
    public function recordAccessChange(Clinic $clinic, ClinicAccessStatus $from, ?ClinicSubscription $subscription): void;

    public function recordFounderPricingRemoved(Clinic $clinic, ?ClinicSubscription $subscription): void;
}
