<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class TestUsersSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $clinic = Clinic::firstOrCreate(
            ['email' => 'clinica@luxclin.app.br'],
            [
                'name' => 'Clínica Luxclin (Dev)',
                'document' => '11222333000181',
                'phone' => '(11) 99999-0000',
                'is_active' => true,
            ]
        );

        app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

        // Garante que as roles existem para o guard api
        $ownerRole = Role::firstOrCreate(['name' => 'owner', 'guard_name' => 'api']);
        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
        $professionalRole = Role::firstOrCreate(['name' => 'professional', 'guard_name' => 'api']);

        // Conta 1 — Owner (dono da clínica, admin master)
        $owner = User::updateOrCreate(
            ['email' => 'owner@luxclin.app.br'],
            [
                'name' => 'Owner Teste',
                'password' => 'password',
                'clinic_id' => $clinic->id,
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );
        $owner->syncRoles([$ownerRole]);

        // Conta 2 — Admin
        $admin = User::updateOrCreate(
            ['email' => 'admin@luxclin.app.br'],
            [
                'name' => 'Admin Teste',
                'password' => 'password',
                'clinic_id' => $clinic->id,
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );
        $admin->syncRoles([$adminRole]);

        // Conta 3 — Profissional
        $professional = User::updateOrCreate(
            ['email' => 'profissional@luxclin.app.br'],
            [
                'name' => 'Ana Lima',
                'password' => 'password',
                'clinic_id' => $clinic->id,
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );
        $professional->syncRoles([$professionalRole]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->command->info('Contas de teste criadas:');
        $this->command->table(
            ['E-mail', 'Senha', 'Papel'],
            [
                ['owner@luxclin.app.br', 'password', 'owner'],
                ['admin@luxclin.app.br', 'password', 'admin'],
                ['profissional@luxclin.app.br', 'password', 'professional'],
            ]
        );
    }
}
