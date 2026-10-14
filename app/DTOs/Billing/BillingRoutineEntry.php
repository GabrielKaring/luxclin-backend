<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

use App\Enums\ClinicAccessStatus;
use App\Enums\PlanCode;

readonly class BillingRoutineEntry
{
    public function __construct(
        public string $clinicId,
        public ClinicAccessStatus $from,
        public ClinicAccessStatus $to,
        public bool $founderPricingRemoved,
        public ?PlanCode $planChangedTo = null,
    ) {}
}
