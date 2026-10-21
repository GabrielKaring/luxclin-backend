<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\DTOs\Billing\ManualSubscriptionGrant;
use App\Enums\ClinicRole;
use App\Enums\PlanCode;
use App\Models\Clinic;
use App\Models\ProfessionalProfile;
use App\Models\User;
use App\Repositories\Contracts\RoleRepositoryInterface;
use App\Services\Billing\EntitlementService;
use App\Services\Billing\ManualSubscriptionService;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class TestUsersSeeder extends Seeder
{
    public function run(RoleRepositoryInterface $roles, ManualSubscriptionService $subscriptions, EntitlementService $entitlements): void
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

        $roles->provisionClinicRoles($clinic->id);

        $grantPremium = function () use ($clinic, $subscriptions): Clinic {
            $subscriptions->grantUnlessSubscribed($clinic, new ManualSubscriptionGrant(PlanCode::Premium, null, null));

            return $clinic;
        };

        $clinic = $clinic->wasRecentlyCreated
            ? $entitlements->settleFinancialModuleSinceAtBirth($clinic, $grantPremium)
            : $grantPremium();

        app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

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
        $owner->syncRoles([ClinicRole::Owner]);
        ProfessionalProfile::firstOrCreate(['user_id' => $owner->id], ['clinic_id' => $clinic->id]);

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
        $admin->syncRoles([ClinicRole::Admin]);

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
        $professional->syncRoles([ClinicRole::Professional]);
        ProfessionalProfile::firstOrCreate(
            ['user_id' => $professional->id],
            ['clinic_id' => $clinic->id, 'job_title' => 'Biomédica esteta'],
        );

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
