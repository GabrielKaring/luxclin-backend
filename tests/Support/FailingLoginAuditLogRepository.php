<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\AuthActivity;
use App\Models\User;
use App\Repositories\Contracts\LoginAuditLogRepositoryInterface;
use RuntimeException;

/** Trilha de login que recusa toda escrita, para observar a proteção sem ela. */
final class FailingLoginAuditLogRepository implements LoginAuditLogRepositoryInterface
{
    public function record(AuthActivity $activity, array $properties, ?User $subject = null, ?User $causer = null): void
    {
        throw new RuntimeException('trilha de auditoria indisponível');
    }
}
