<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Enums\ClinicRole;
use App\Enums\PermissionName;
use App\Models\User;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\PermissionAuditRepositoryInterface;
use App\Repositories\Contracts\RoleRepositoryInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

class PermissionMatrixService
{
    public function __construct(
        private readonly RoleRepositoryInterface $roles,
        private readonly ClinicRepositoryInterface $clinics,
        private readonly PermissionAuditRepositoryInterface $audit,
    ) {}

    /**
     * Os quatro papéis de equipe da clínica do ator, na ordem de `ClinicRole`.
     *
     * @return list<RolePermissions>
     *
     * @throws ModelNotFoundException
     */
    public function show(User $actor): array
    {
        $clinicRoles = $this->roles->clinicRoles($actor->clinic_id);

        return array_map(
            fn (ClinicRole $role): RolePermissions => new RolePermissions(
                $role,
                array_values(array_filter(
                    $this->roles->permissionsOf($clinicRoles->get($role->value) ?? throw new ModelNotFoundException),
                    fn (PermissionName $permission): bool => $permission->inMatrix(),
                )),
            ),
            ClinicRole::cases(),
        );
    }

    /**
     * Substitui o conjunto de permissões do papel na clínica do ator e registra uma entrada de trilha por
     * permissão concedida ou revogada, na mesma transação da troca.
     *
     * @param  list<PermissionName>  $permissions
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException
     */
    public function update(User $actor, ClinicRole $role, array $permissions): RolePermissions
    {
        if (! $role->isEditable()) {
            throw new AuthorizationException('O papel owner tem todas as permissões e não pode ser editado.');
        }

        $clinic = $this->clinics->find($actor->clinic_id) ?? throw new ModelNotFoundException;

        return DB::transaction(function () use ($actor, $clinic, $role, $permissions): RolePermissions {
            $roleModel = $this->roles->lockClinicRole($clinic->id, $role) ?? throw new ModelNotFoundException;
            $before = $this->roles->permissionsOf($roleModel);

            $this->roles->syncPermissions($roleModel, $permissions);

            foreach ($this->changes($before, $permissions) as [$permission, $granted]) {
                $this->audit->recordRolePermissionChange($clinic, $actor, $role, $permission, $granted);
            }

            return new RolePermissions($role, $this->roles->permissionsOf($roleModel));
        });
    }

    /**
     * @param  list<PermissionName>  $before
     * @param  list<PermissionName>  $after
     * @return list<array{PermissionName, bool}>
     */
    private function changes(array $before, array $after): array
    {
        $changes = [];

        foreach (PermissionName::cases() as $permission) {
            $had = in_array($permission, $before, true);
            $has = in_array($permission, $after, true);

            if ($had !== $has) {
                $changes[] = [$permission, $has];
            }
        }

        return $changes;
    }
}
