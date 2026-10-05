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
}
