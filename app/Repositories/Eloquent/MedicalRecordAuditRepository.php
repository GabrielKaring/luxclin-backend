<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\User;
use App\Repositories\Contracts\MedicalRecordAuditRepositoryInterface;

class MedicalRecordAuditRepository implements MedicalRecordAuditRepositoryInterface
{
    private const LOG_NAME = 'medical-records';

    private const EXPORTED = 'medical_record.exported';

    public function recordExport(User $patient, User $actor, int $sessions, int $alerts, int $notes): void
    {
        activity()
            ->useLog(self::LOG_NAME)
            ->performedOn($patient)
            ->causedBy($actor)
            ->withProperties([
                'sessions' => $sessions,
                'alerts' => $alerts,
                'notes' => $notes,
            ])
            ->log(self::EXPORTED);
    }
}
