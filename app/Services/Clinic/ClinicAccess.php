<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Enums\ClinicAccessStatus;
use Carbon\CarbonInterface;

final readonly class ClinicAccess
{
    public function __construct(
        public ClinicAccessStatus $status,
        public ?CarbonInterface $trialEndsAt = null,
        public ?CarbonInterface $deletionAt = null,
        public ?CarbonInterface $currentPeriodEnd = null,
        public ?CarbonInterface $graceEndsAt = null,
        public ?CarbonInterface $blockedAt = null,
    ) {}
}
