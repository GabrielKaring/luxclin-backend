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
            ['email' => 'clinica@luxclin.dev'],
            [
                'name' => 'Clínica Luxclin (Dev)',
                'document' => '00.000.000/0001-00',
                'phone' => '(11) 99999-0000',
                'is_active' => true,
            ]
        );

        app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

        // Garante que as roles existem para o guard api
        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
        $professionalRole = Role::firstOrCreate(['name' => 'professional', 'guard_name' => 'api']);

        // Conta 1 — Admin
        $admin = User::updateOrCreate(
            ['email' => 'admin@luxclin.dev'],
            [
                'name' => 'Admin Teste',
                'password' => 'password',
                'clinic_id' => $clinic->id,
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );
        $admin->syncRoles([$adminRole]);

        // Conta 2 — Profissional
        $professional = User::updateOrCreate(
            ['email' => 'profissional@luxclin.dev'],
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
                ['admin@luxclin.dev', 'password', 'admin'],
                ['profissional@luxclin.dev', 'password', 'professional'],
            ]
        );
    }
}
