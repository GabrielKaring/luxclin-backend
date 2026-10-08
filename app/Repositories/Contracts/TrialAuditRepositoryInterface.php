<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\ClinicAccessStatus;
use App\Enums\TrialActivity;
use App\Models\Clinic;

interface TrialAuditRepositoryInterface
{
    public function recordTransition(Clinic $clinic, TrialActivity $activity, ClinicAccessStatus $from): void;

    /**
     * Sem subject: a clínica já não existe quando a eliminação é registrada.
     *
     * @param  array<string, int>  $counts
     */
    public function recordPurge(Clinic $clinic, array $counts): void;
}
