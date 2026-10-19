<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\ClinicRole;
use App\Enums\PermissionName;
use App\Repositories\Eloquent\RoleRepository;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

/**
 * Atalho só de teste: grava os papéis de equipe de uma clínica nova em duas instruções. Clínica que já tem
 * papel, ou catálogo que não cobre os defaults, vai pelo caminho real.
 */
final class BatchRoleRepository extends RoleRepository
{
    public function provisionClinicRoles(string $clinicId): void
    {
        $catalog = $this->catalog();

        $permissionIdsByRole = [];

        foreach (ClinicRole::cases() as $clinicRole) {
            $permissionIdsByRole[$clinicRole->value] = array_map(
                fn (PermissionName $permission): ?int => $catalog->get($permission->value)?->getKey(),
                $clinicRole->defaultPermissions(),
            );
        }

        $rolesTable = config('permission.table_names.roles');

        if (in_array(null, array_merge(...array_values($permissionIdsByRole)), true)
            || DB::table($rolesTable)->where($this->teamKey(), $clinicId)->exists()) {
            parent::provisionClinicRoles($clinicId);

            return;
        }

        $roleIds = $this->insertRoles($rolesTable, $clinicId, array_keys($permissionIdsByRole));

        $rows = [];

        foreach ($permissionIdsByRole as $roleName => $permissionIds) {
            foreach (array_unique($permissionIds) as $permissionId) {
                $rows[] = [
                    $this->registrar->pivotPermission => $permissionId,
                    $this->registrar->pivotRole => $roleIds[$roleName],
                ];
            }
        }

        DB::table(config('permission.table_names.role_has_permissions'))->insert($rows);

        $this->registrar->forgetCachedPermissions();
        $this->forgetCachedPermissionsAfterCommit();
    }

    /**
     * Uma instrução só, com o id serial de volta pelo `RETURNING`.
     *
     * @param  list<string>  $roleNames
     * @return array<string, int>
     */
    private function insertRoles(string $rolesTable, string $clinicId, array $roleNames): array
    {
        $timestamp = (new Role)->freshTimestampString();
        $bindings = [];

        foreach ($roleNames as $roleName) {
            array_push($bindings, $clinicId, $roleName, self::GUARD, $timestamp, $timestamp);
        }

        $inserted = DB::select(
            'insert into '.$rolesTable.' ('.$this->teamKey().', name, guard_name, created_at, updated_at) values '
                .implode(', ', array_fill(0, count($roleNames), '(?, ?, ?, ?, ?)'))
                .' returning id, name',
            $bindings,
            false,
        );

        return array_column($inserted, 'id', 'name');
    }
}
