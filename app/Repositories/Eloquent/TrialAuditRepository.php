<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ActivityLogName;
use App\Enums\ClinicAccessStatus;
use App\Enums\TrialActivity;
use App\Enums\TrialFingerprintKind;
use App\Models\Clinic;
use App\Repositories\Contracts\TrialAuditRepositoryInterface;

class TrialAuditRepository implements TrialAuditRepositoryInterface
{
    public function recordTransition(Clinic $clinic, TrialActivity $activity, ClinicAccessStatus $from, ?TrialFingerprintKind $reused = null): void
    {
        $properties = [
            'old' => $from->value,
            'new' => $clinic->access_status->value,
            'trial_ends_at' => $clinic->trial_ends_at?->toISOString(),
        ];

        if ($reused !== null) {
            $properties['reused'] = $reused->value;
        }

        activity()
            ->useLog(ActivityLogName::Trial->value)
            ->performedOn($clinic)
            ->withProperties($properties)
            ->log($activity->value);
    }

    public function recordPurge(Clinic $clinic, array $counts): void
    {
        activity()
            ->useLog(ActivityLogName::Trial->value)
            ->withProperties([
                'clinic_id' => $clinic->id,
                'old' => $clinic->access_status->value,
                'trial_ends_at' => $clinic->trial_ends_at?->toISOString(),
                'trial_deletion_warned_at' => $clinic->trial_deletion_warned_at?->toISOString(),
                'counts' => $counts,
            ])
            ->log(TrialActivity::Purged->value);
    }
}
