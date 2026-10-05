<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ActivityLogName;
use App\Enums\ClinicRole;
use App\Enums\PermissionActivity;
use App\Enums\PermissionName;
use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\PermissionAuditRepositoryInterface;

class PermissionAuditRepository implements PermissionAuditRepositoryInterface
{
    /**
     * O subject é a clínica, e não o papel: `activity_log.subject_id` é uuid e o id do papel é inteiro.
     */
    public function recordRolePermissionChange(
        Clinic $clinic,
        User $actor,
        ClinicRole $role,
        PermissionName $permission,
        bool $granted,
    ): void {
        activity()
            ->useLog(ActivityLogName::Permissions->value)
            ->performedOn($clinic)
            ->causedBy($actor)
            ->withProperties([
                'role' => $role->value,
                'permission' => $permission->value,
                'old' => ! $granted,
                'new' => $granted,
            ])
            ->log(PermissionActivity::of($granted)->value);
    }
}
