<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ActivityLogName;
use App\Enums\MedicalRecordActivity;
use App\Models\User;
use App\Repositories\Contracts\MedicalRecordAuditRepositoryInterface;

class MedicalRecordAuditRepository implements MedicalRecordAuditRepositoryInterface
{
    public function recordExport(User $patient, User $actor, int $sessions, int $alerts, int $notes): void
    {
        activity()
            ->useLog(ActivityLogName::MedicalRecords->value)
            ->performedOn($patient)
            ->causedBy($actor)
            ->withProperties([
                'sessions' => $sessions,
                'alerts' => $alerts,
                'notes' => $notes,
            ])
            ->log(MedicalRecordActivity::Exported->value);
    }
}
