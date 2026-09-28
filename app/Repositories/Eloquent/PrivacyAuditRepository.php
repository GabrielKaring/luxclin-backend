<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\DataSubjectRequest;
use App\Models\User;
use App\Repositories\Contracts\PrivacyAuditRepositoryInterface;

class PrivacyAuditRepository implements PrivacyAuditRepositoryInterface
{
    private const LOG_NAME = 'privacy';

    private const ANONYMIZED = 'subject.anonymized';

    public function recordAnonymization(User $subject, User $actor, DataSubjectRequest $request): void
    {
        activity()
            ->useLog(self::LOG_NAME)
            ->performedOn($subject)
            ->causedBy($actor)
            ->withProperties(['data_subject_request_id' => $request->id])
            ->log(self::ANONYMIZED);
    }
}
