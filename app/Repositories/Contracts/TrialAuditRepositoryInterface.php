<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\ClinicAccessStatus;
use App\Enums\TrialActivity;
use App\Models\Clinic;

interface TrialAuditRepositoryInterface
{
    public function recordTransition(Clinic $clinic, TrialActivity $activity, ClinicAccessStatus $from): void;
}
