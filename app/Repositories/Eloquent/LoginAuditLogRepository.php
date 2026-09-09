<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\User;
use App\Repositories\Contracts\LoginAuditLogRepositoryInterface;

class LoginAuditLogRepository implements LoginAuditLogRepositoryInterface
{
    /** Separa a trilha do login do log que as traits dos models produzem. */
    private const LOG_NAME = 'auth';

    public function record(string $description, array $properties, ?User $subject = null, ?User $causer = null): void
    {
        $activity = activity()->useLog(self::LOG_NAME)->withProperties($properties);

        if ($subject !== null) {
            $activity->performedOn($subject);
        }

        if ($causer !== null) {
            $activity->causedBy($causer);
        }

        $activity->log($description);
    }
}
