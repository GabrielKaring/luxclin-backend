<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Seed com os papéis e permissões do sistema Luxclin.
 *
 * Baseado na Matriz de Permissões (RBAC) do projeto.
 * Roles: owner, admin, professional, receptionist, client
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
            'medical-records.update',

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
            'medical-records.update',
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

        $permissions = Permission::whereIn('name', $permissionNames)
            ->where('guard_name', 'api')
            ->get();

        $role->syncPermissions($permissions);
    }
}
