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
 * Roles: admin, professional, receptionist, client
 */
class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        // Reseta o cache de permissões
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // Permissões organizadas por módulo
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

        // Papel: Admin (acesso total)
        $admin = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
        $admin->syncPermissions($permissions);

        // Papel: Profissional
        $professional = Role::firstOrCreate(['name' => 'professional', 'guard_name' => 'api']);
        $professional->syncPermissions([
            'appointments.view-own',
            'medical-records.view',
            'medical-records.create',
            'financial.view-own-commissions',
        ]);

        // Papel: Recepcionista
        $receptionist = Role::firstOrCreate(['name' => 'receptionist', 'guard_name' => 'api']);
        $receptionist->syncPermissions([
            'appointments.view-all',
            'appointments.view-own',
            'appointments.create',
            'appointments.edit',
            'financial.create-transaction',
            'patients.view',
            'patients.create',
            'patients.edit',
        ]);

        // Papel: Cliente (paciente)
        $client = Role::firstOrCreate(['name' => 'client', 'guard_name' => 'api']);
        $client->syncPermissions([
            'appointments.create',
            'patients.view-own-portal',
        ]);
    }
}
