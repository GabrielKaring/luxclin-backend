<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\ClinicRole;
use App\Enums\PermissionName;
use App\Models\Clinic;
use App\Models\User;

interface PermissionAuditRepositoryInterface
{
    public function recordRolePermissionChange(
        Clinic $clinic,
        User $actor,
        ClinicRole $role,
        PermissionName $permission,
        bool $granted,
    ): void;

    public function recordUserRoleAssigned(User $actor, User $user, ClinicRole $role): void;

    public function recordUserRoleChanged(User $actor, User $user, ?string $old, ClinicRole $new): void;
}
