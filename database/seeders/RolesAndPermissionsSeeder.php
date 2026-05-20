<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Seed com os papéis e permissões do sistema Luxclin.
 *
 * Baseado na Matriz de Permissões (RBAC) do projeto.
 * Roles: admin, professional, receptionist, client
 */
class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $permissions = [
            // Agenda
            'appointments.view-all',
            'appointments.view-own',
            'appointments.create',
            'appointments.edit',
            'appointments.delete',

            // Clínico (Prontuário)
            'medical-records.view',
            'medical-records.create',

            // Financeiro
            'financial.view-reports',
            'financial.create-transaction',
            'financial.view-own-commissions',

            // Pacientes
            'patients.view',
            'patients.create',
            'patients.edit',
            'patients.delete',
            'patients.view-own-portal',

            // Configurações
            'settings.manage-services',
            'settings.manage-team',
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'api']);
        }

        $this->assignRolePermissions('owner', $permissions);

        $this->assignRolePermissions('admin', $permissions);

        $this->assignRolePermissions('professional', [
            'appointments.view-own',
            'medical-records.view',
            'medical-records.create',
            'financial.view-own-commissions',
        ]);

        $this->assignRolePermissions('receptionist', [
            'appointments.view-all',
            'appointments.view-own',
            'appointments.create',
            'appointments.edit',
            'financial.create-transaction',
            'patients.view',
            'patients.create',
            'patients.edit',
        ]);

        $this->assignRolePermissions('client', [
            'appointments.create',
            'patients.view-own-portal',
        ]);
    }

    private function assignRolePermissions(string $roleName, array $permissionNames): void
    {
        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'api']);

        $permissionIds = Permission::whereIn('name', $permissionNames)
            ->where('guard_name', 'api')
            ->pluck('id');

        $rows = $permissionIds->map(fn ($id) => [
            'permission_id' => $id,
            'role_id' => $role->id,
        ])->all();

        DB::table('role_has_permissions')->upsert($rows, ['permission_id', 'role_id']);
    }
}
