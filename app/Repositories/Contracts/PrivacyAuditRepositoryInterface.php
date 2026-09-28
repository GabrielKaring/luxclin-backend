<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\DataSubjectRequest;
use App\Models\User;

interface PrivacyAuditRepositoryInterface
{
    public function recordAnonymization(User $subject, User $actor, DataSubjectRequest $request): void;

    public function expungeSubjectPii(User $subject): void;
}
