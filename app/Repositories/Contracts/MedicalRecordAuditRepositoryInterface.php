<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\User;

interface MedicalRecordAuditRepositoryInterface
{
    public function recordExport(User $patient, User $actor, int $sessions, int $alerts, int $notes): void;
}
