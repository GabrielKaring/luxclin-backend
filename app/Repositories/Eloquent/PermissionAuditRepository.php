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

    public function recordUserRoleAssigned(User $actor, User $user, ClinicRole $role): void
    {
        $this->recordUserRole(PermissionActivity::UserRoleAssigned, $actor, $user, null, $role);
    }

    public function recordUserRoleChanged(User $actor, User $user, ?string $old, ClinicRole $new): void
    {
        $this->recordUserRole(PermissionActivity::UserRoleChanged, $actor, $user, $old, $new);
    }

    private function recordUserRole(PermissionActivity $activity, User $actor, User $user, ?string $old, ClinicRole $new): void
    {
        activity()
            ->useLog(ActivityLogName::Permissions->value)
            ->performedOn($user)
            ->causedBy($actor)
            ->withProperties(['old' => $old, 'new' => $new->value])
            ->log($activity->value);
    }
}
