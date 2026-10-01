<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ActivityLogName;
use App\Enums\AuthActivity;
use App\Models\User;
use App\Repositories\Contracts\LoginAuditLogRepositoryInterface;

class LoginAuditLogRepository implements LoginAuditLogRepositoryInterface
{
    public function record(AuthActivity $activity, array $properties, ?User $subject = null, ?User $causer = null): void
    {
        $entry = activity()->useLog(ActivityLogName::Auth->value)->withProperties($properties);

        if ($subject !== null) {
            $entry->performedOn($subject);
        }

        if ($causer !== null) {
            $entry->causedBy($causer);
        }

        $entry->log($activity->value);
    }
}
