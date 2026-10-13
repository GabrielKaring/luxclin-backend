<?php

declare(strict_types=1);

use App\Enums\ClinicAccessStatus;
use App\Enums\PermissionName;
use App\Enums\PlanCode;
use App\Enums\PlanModule;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\User;
use App\Services\Billing\EntitlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const PLAN_MODULE_PAID_PERMISSIONS = ['financial.view-reports', 'financial.view-own-commissions', 'analytics.view'];

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-10-10 12:00:00', 'UTC'));
    config(['billing.enforce_modules' => true]);
    Clinic::factory()->subscribed(PlanCode::Premium)->create();
});

function planModuleMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user->fresh();
}

describe('rotas de módulo pago', function (): void {
    it('recusa com PLAN_UPGRADE_REQUIRED, o módulo e o menor plano que o inclui a rota de módulo fora do plano da clínica, antes da permissão, qualquer que seja o papel', function (Closure $makeClinic, string $role, string $uri, string $module, string $requiredPlan): void {
        Passport::actingAs(planModuleMember($makeClinic(), $role));

        $body = $this->getJson($uri)->assertForbidden()->json();

        expect(array_keys($body))->toEqualCanonicalizing(['error', 'code', 'message', 'module', 'required_plan'])
            ->and($body)->toMatchArray(['error' => true, 'code' => 'PLAN_UPGRADE_REQUIRED', 'module' => $module, 'required_plan' => $requiredPlan])
            ->and($body['message'])->toBeString()->not->toBeEmpty();
    })->with([
        'relatório financeiro do owner, sem assinatura' => [fn (): Clinic => Clinic::factory()->create(), 'owner', '/api/v1/financial/summary', 'financial', 'profissional'],
        'relatório financeiro da recepção, que nem tem a permissão' => [fn (): Clinic => Clinic::factory()->create(), 'receptionist', '/api/v1/financial/summary', 'financial', 'profissional'],
        'portal do paciente, com assinatura Essencial' => [fn (): Clinic => Clinic::factory()->subscribed(PlanCode::Essencial)->create(), 'client', '/api/v1/portal/profile', 'client_portal', 'profissional'],
        'análises no teste gratuito' => [fn (): Clinic => Clinic::factory()->trial()->create(), 'owner', '/api/v1/analytics/age-bands', 'predictive_analytics', 'premium'],
    ]);

    it('abre a rota do módulo que o plano inclui, a de qualquer módulo com a limitação desligada e a LGPD do titular em qualquer plano', function (Closure $makeClinic, bool $enforceModules, string $role, string $uri): void {
        config(['billing.enforce_modules' => $enforceModules]);
        Passport::actingAs(planModuleMember($makeClinic(), $role));

        $this->getJson($uri)->assertOk();
    })->with([
        'portal do paciente no teste gratuito' => [fn (): Clinic => Clinic::factory()->trial()->create(), true, 'client', '/api/v1/portal/profile'],
        'análises sem assinatura, com a limitação desligada' => [fn (): Clinic => Clinic::factory()->create(), false, 'owner', '/api/v1/analytics/age-bands'],
        'solicitações LGPD do titular sem assinatura' => [fn (): Clinic => Clinic::factory()->create(), true, 'client', '/api/v1/privacy/requests'],
    ]);
});

describe('permissão concedida de módulo fora do plano', function (): void {
    it('nega no can() e nas checagens do Spatie a permissão concedida ao papel cujo módulo está fora do plano, mantendo a permissão sem módulo e a decisão da chave', function (): void {
        $essencialOwner = planModuleMember(Clinic::factory()->create(), 'owner');

        expect($essencialOwner->can('financial.view-reports'))->toBeFalse()
            ->and($essencialOwner->hasAnyPermission(PLAN_MODULE_PAID_PERMISSIONS))->toBeFalse()
            ->and($essencialOwner->checkPermissionTo(PermissionName::FinancialViewOwnCommissions))->toBeFalse()
            ->and($essencialOwner->can('appointments.view-all'))->toBeTrue()
            ->and($essencialOwner->getAllPermissions()->pluck('name')->all())->toContain(...PLAN_MODULE_PAID_PERMISSIONS);

        config(['billing.enforce_modules' => false]);

        expect($essencialOwner->can('financial.view-reports'))->toBeTrue();

        config(['billing.enforce_modules' => true]);
        $profissionalOwner = planModuleMember(Clinic::factory()->subscribed(PlanCode::Profissional)->create(), 'owner');

        expect($profissionalOwner->can('financial.view-reports'))->toBeTrue()
            ->and($profissionalOwner->can('analytics.view'))->toBeFalse();
    });

    it('esconde do painel o faturamento do dia ao owner da clínica sem o módulo financeiro', function (): void {
        Passport::actingAs(planModuleMember(Clinic::factory()->create(), 'owner'));

        $today = $this->getJson('/api/v1/dashboard')->assertOk()->json('data.today');

        expect($today)->toHaveKey('revenue')
            ->and($today['revenue'])->toBeNull();
    });
});

describe('/me', function (): void {
    it('mostra no /me só as permissões que valem no plano da clínica, sem mascarar a listagem de usuários', function (): void {
        $owner = planModuleMember(Clinic::factory()->create(), 'owner');
        Passport::actingAs($owner);

        $mePermissions = $this->getJson('/api/v1/me')->assertOk()->json('data.permissions');
        $listedPermissions = collect($this->getJson('/api/v1/users')->assertOk()->json('data'))->firstWhere('id', $owner->id)['permissions'];

        expect($listedPermissions)->toContain(...PLAN_MODULE_PAID_PERMISSIONS)
            ->and($mePermissions)->toEqualCanonicalizing(array_values(array_diff($listedPermissions, PLAN_MODULE_PAID_PERMISSIONS)))
            ->and($mePermissions)->toContain('appointments.view-all', 'billing.manage');
    });

    it('entrega ao paciente do portal o /me sem plano, cobrança e datas da assinatura, mesmo com o período pago preenchido', function (): void {
        $clinic = Clinic::factory()->create();
        ClinicSubscription::factory()->plan(PlanCode::Profissional)->until(now()->addMonth())->create(['clinic_id' => $clinic->id]);
        Passport::actingAs(planModuleMember($clinic, 'client'));

        $data = $this->getJson('/api/v1/me')->assertOk()->json('data');

        expect($data['clinic'])->not->toHaveKey('plan')
            ->and($data['clinic'])->not->toHaveKey('billing')
            ->and(array_keys($data['clinic']['access']))->toEqualCanonicalizing(['status', 'trial_ends_at', 'deletion_at'])
            ->and($data['clinic']['access']['status'])->toBe('active')
            ->and($data['permissions'])->toBe(['patients.view-own-portal']);
    });
});

it('reconhece no mesmo processo o módulo que a clínica ganha ao mudar de situação, sem reaproveitar o plano lido antes', function (): void {
    $clinic = Clinic::factory()->create();
    $entitlements = app(EntitlementService::class);

    expect($entitlements->hasModuleInClinic($clinic->id, PlanModule::ClientPortal))->toBeFalse();

    $clinic->update(['access_status' => ClinicAccessStatus::Trial, 'trial_ends_at' => now()->addDays(14)]);

    expect($entitlements->hasModuleInClinic($clinic->id, PlanModule::ClientPortal))->toBeTrue();
});
