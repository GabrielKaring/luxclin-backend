<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\ClinicRole;
use App\Enums\PermissionName;
use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\PermissionAuditRepositoryInterface;
use RuntimeException;

/** Trilha de permissões que recusa já a primeira escrita; não reproduz falha parcial no meio de várias gravações. */
final class FailingPermissionAuditRepository implements PermissionAuditRepositoryInterface
{
    public function recordRolePermissionChange(Clinic $clinic, User $actor, ClinicRole $role, PermissionName $permission, bool $granted): void
    {
        throw new RuntimeException('activity_log indisponível');
    }

    public function recordUserRoleAssigned(User $actor, User $user, ClinicRole $role): void
    {
        throw new RuntimeException('activity_log indisponível');
    }

    public function recordUserRoleChanged(User $actor, User $user, ?string $old, ClinicRole $new): void
    {
        throw new RuntimeException('activity_log indisponível');
    }
}
