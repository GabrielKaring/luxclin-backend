<?php

declare(strict_types=1);

use App\Enums\BillingInterval;
use App\Enums\PlanCode;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\Commission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const PLAN_PROFILE_NOW = '2026-10-10 12:00:00';

const PLAN_PROFILE_ALL_MODULES = ['financial', 'client_portal', 'predictive_analytics'];

beforeEach(function (): void {
    $this->travelTo(Carbon::parse(PLAN_PROFILE_NOW, 'UTC'));
    config(['billing.enforce_modules' => true]);
});

function planProfileMember(Clinic $clinic, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, ...$attributes]);
    $user->assignRole($role);

    return $user;
}

function planProfileOf(User $viewer, string $block = 'plan'): array
{
    Passport::actingAs($viewer);

    return test()->getJson('/api/v1/me')->assertOk()->json("data.clinic.{$block}");
}

function planProfileUsedEverything(Clinic $clinic): void
{
    Commission::factory()->create(['clinic_id' => $clinic->id]);
    planProfileMember($clinic, 'client');
}

it('lê no /me o plano efetivo da própria clínica, sem herdar a assinatura nem o uso de outra clínica', function (Closure $makeClinic, bool $enforceModules, array $expected): void {
    $other = Clinic::factory()->subscribed(PlanCode::Premium)->founder()->create();
    planProfileUsedEverything($other);
    config(['billing.enforce_modules' => $enforceModules]);

    $plan = planProfileOf(planProfileMember($makeClinic(), 'owner'));

    expect(Arr::except($plan, 'modules'))->toBe(Arr::except($expected, 'modules'))
        ->and($plan['modules'])->toEqualCanonicalizing($expected['modules']);
})->with([
    'em teste' => [
        fn (): Clinic => Clinic::factory()->trial()->create(),
        true,
        ['code' => 'profissional', 'interval' => null, 'source' => 'trial', 'modules' => ['financial', 'client_portal'], 'founder' => false, 'scheduled_change' => null, 'recommended' => 'essencial'],
    ],
    'com o teste vencido' => [
        fn (): Clinic => Clinic::factory()->trialExpired()->create(),
        true,
        ['code' => 'profissional', 'interval' => null, 'source' => 'trial', 'modules' => ['financial', 'client_portal'], 'founder' => false, 'scheduled_change' => null, 'recommended' => 'essencial'],
    ],
    'com cortesia manual até uma data, sendo fundadora' => [
        function (): Clinic {
            $clinic = Clinic::factory()->founder()->create();
            ClinicSubscription::factory()->plan(PlanCode::Premium)->until(now()->addMonth())->create(['clinic_id' => $clinic->id]);

            return $clinic;
        },
        true,
        ['code' => 'premium', 'interval' => null, 'source' => 'manual', 'modules' => PLAN_PROFILE_ALL_MODULES, 'founder' => true, 'scheduled_change' => null, 'recommended' => null],
    ],
    'com assinatura paga e troca agendada para o fim do período' => [
        function (): Clinic {
            $clinic = Clinic::factory()->create();
            ClinicSubscription::factory()->gateway(BillingInterval::Monthly)->create([
                'clinic_id' => $clinic->id,
                'scheduled_plan' => PlanCode::Essencial,
                'scheduled_interval' => BillingInterval::Monthly,
                'scheduled_change_at' => Carbon::parse('2026-11-10 12:00:00', 'UTC'),
            ]);

            return $clinic;
        },
        true,
        ['code' => 'profissional', 'interval' => 'monthly', 'source' => 'gateway', 'modules' => ['financial', 'client_portal'], 'founder' => false, 'scheduled_change' => ['plan' => 'essencial', 'interval' => 'monthly', 'effective_at' => '2026-11-10T12:00:00.000000Z'], 'recommended' => null],
    ],
    'legada, anterior à cobrança' => [
        function (): Clinic {
            $clinic = Clinic::factory()->create();
            ClinicSubscription::factory()->legacy()->create(['clinic_id' => $clinic->id]);

            return $clinic;
        },
        true,
        ['code' => 'premium', 'interval' => null, 'source' => 'legacy', 'modules' => PLAN_PROFILE_ALL_MODULES, 'founder' => false, 'scheduled_change' => null, 'recommended' => null],
    ],
    'ativa sem assinatura' => [
        fn (): Clinic => Clinic::factory()->create(),
        true,
        ['code' => 'essencial', 'interval' => null, 'source' => null, 'modules' => [], 'founder' => false, 'scheduled_change' => null, 'recommended' => null],
    ],
    'ativa só com assinatura já encerrada' => [
        function (): Clinic {
            $clinic = Clinic::factory()->create();
            ClinicSubscription::factory()->plan(PlanCode::Premium)->ended()->create(['clinic_id' => $clinic->id]);

            return $clinic;
        },
        true,
        ['code' => 'essencial', 'interval' => null, 'source' => null, 'modules' => [], 'founder' => false, 'scheduled_change' => null, 'recommended' => null],
    ],
    'ativa sem assinatura, com a limitação por plano desligada no ambiente' => [
        fn (): Clinic => Clinic::factory()->create(),
        false,
        ['code' => 'essencial', 'interval' => null, 'source' => null, 'modules' => PLAN_PROFILE_ALL_MODULES, 'founder' => false, 'scheduled_change' => null, 'recommended' => null],
    ],
]);

it('mantém a limitação por plano quando a configuração em cache não tem a chave', function (): void {
    config(['billing' => Arr::except(config('billing'), 'enforce_modules')]);

    expect(planProfileOf(planProfileMember(Clinic::factory()->create(), 'owner')))
        ->toMatchArray(['code' => 'essencial', 'modules' => []]);
});

it('recomenda o Profissional no fim do teste só à clínica que gerou comissão ou tem cliente com conta no portal', function (Closure $use, string $recommended): void {
    $clinic = Clinic::factory()->trial()->create();
    $use($clinic);

    expect(planProfileOf(planProfileMember($clinic, 'owner'))['recommended'])->toBe($recommended);
})->with([
    'gerou comissão' => [fn (Clinic $clinic) => Commission::factory()->create(['clinic_id' => $clinic->id]), 'profissional'],
    'tem cliente com conta no portal' => [fn (Clinic $clinic) => planProfileMember($clinic, 'client'), 'profissional'],
    'só tem paciente cadastrado, sem conta no portal' => [fn (Clinic $clinic) => planProfileMember($clinic, 'client', ['password' => null]), 'essencial'],
]);

it('deixa só o owner gerenciar a assinatura e aponta a todos o owner ativo mais antigo como contato', function (string $role, bool $canManage): void {
    $clinic = Clinic::factory()->create();
    planProfileMember($clinic, 'owner', ['name' => 'Olga Desligada', 'is_active' => false, 'created_at' => now()->subYears(2)]);
    planProfileMember($clinic, 'owner', ['name' => 'Beatriz Fundadora', 'created_at' => now()->subYear()]);
    planProfileMember($clinic, 'owner', ['name' => 'Carla Sócia', 'created_at' => now()->subMonth()]);

    expect(planProfileOf(planProfileMember($clinic, $role), 'billing'))
        ->toBe(['can_manage' => $canManage, 'contact_name' => 'Beatriz Fundadora']);
})->with([
    'owner' => ['owner', true],
    'admin' => ['admin', false],
    'profissional' => ['professional', false],
    'recepção' => ['receptionist', false],
]);

it('responde o /me com o contato nulo quando a clínica não tem owner ativo', function (): void {
    $clinic = Clinic::factory()->create();
    planProfileMember($clinic, 'owner', ['is_active' => false]);

    $billing = planProfileOf(planProfileMember($clinic, 'admin'), 'billing');

    expect($billing)->toHaveKey('contact_name')
        ->and($billing['contact_name'])->toBeNull();
});
