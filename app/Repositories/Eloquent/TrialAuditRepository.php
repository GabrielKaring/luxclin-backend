<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ActivityLogName;
use App\Enums\ClinicAccessStatus;
use App\Enums\TrialActivity;
use App\Models\Clinic;
use App\Repositories\Contracts\TrialAuditRepositoryInterface;

class TrialAuditRepository implements TrialAuditRepositoryInterface
{
    public function recordTransition(Clinic $clinic, TrialActivity $activity, ClinicAccessStatus $from): void
    {
        activity()
            ->useLog(ActivityLogName::Trial->value)
            ->performedOn($clinic)
            ->withProperties([
                'old' => $from->value,
                'new' => $clinic->access_status->value,
                'trial_ends_at' => $clinic->trial_ends_at?->toISOString(),
            ])
            ->log($activity->value);
    }
}
