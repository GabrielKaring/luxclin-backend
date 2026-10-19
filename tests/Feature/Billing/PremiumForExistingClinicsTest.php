<?php

declare(strict_types=1);

use App\Enums\PlanCode;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Services\Billing\EntitlementService;
use Database\Seeders\DemoAgendaSeeder;
use Database\Seeders\TestUsersSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

uses(RefreshDatabase::class);

function legacyGrantMigration(): Migration
{
    return require database_path('migrations/2026_10_10_000004_grant_legacy_subscriptions_to_active_clinics.php');
}

function clinicSubscriptionsOf(Clinic $clinic): Collection
{
    return ClinicSubscription::query()->where('clinic_id', $clinic->id)->get();
}

function expectSingleIndefinitePremium(Clinic $clinic): void
{
    $subscriptions = clinicSubscriptionsOf($clinic);

    expect($subscriptions)->toHaveCount(1)
        ->and($subscriptions->sole()->plan)->toBe(PlanCode::Premium)
        ->and($subscriptions->sole()->status)->toBe(SubscriptionStatus::Active)
        ->and($subscriptions->sole()->current_period_end)->toBeNull();
}

it('dá Premium legado e sem data de fim às clínicas ativas que já existiam, e nada às que estão em teste', function (): void {
    $active = Clinic::factory()->create();
    $trial = Clinic::factory()->trial()->create();
    $trialExpired = Clinic::factory()->trialExpired()->create();
    $courtesy = Clinic::factory()->subscribed(PlanCode::Profissional)->create();

    legacyGrantMigration()->up();

    expectSingleIndefinitePremium($active);
    expect(clinicSubscriptionsOf($active)->sole()->source)->toBe(SubscriptionSource::Legacy)
        ->and(clinicSubscriptionsOf($trial))->toBeEmpty()
        ->and(clinicSubscriptionsOf($trialExpired))->toBeEmpty()
        ->and(clinicSubscriptionsOf($courtesy)->sole()->source)->toBe(SubscriptionSource::Manual);
});

function devClinic(): Clinic
{
    return Clinic::query()->where('email', 'clinica@luxclin.app.br')->sole();
}

it('semeia a clínica dos usuários de teste com Premium e sem marco do módulo financeiro, cobrindo comissão de atendimento antigo mesmo semeada de novo', function (): void {
    config(['billing.enforce_modules' => true]);

    $this->seed(TestUsersSeeder::class);

    expect(devClinic()->financial_module_since)->toBeNull()
        ->and(app(EntitlementService::class)->financialModuleCovers(devClinic(), now()->subYear()))->toBeTrue();

    $this->seed(TestUsersSeeder::class);

    expectSingleIndefinitePremium(devClinic());
    expect(devClinic()->financial_module_since)->toBeNull();
});

it('preserva o marco do módulo financeiro já gravado na clínica dos usuários de teste ao semear de novo', function (): void {
    config(['billing.enforce_modules' => true]);
    $this->seed(TestUsersSeeder::class);
    $recordedSince = Carbon::parse('2026-01-15 09:30:00', 'UTC');
    devClinic()->forceFill(['financial_module_since' => $recordedSince])->save();

    $this->travel(1)->days();
    $this->seed(TestUsersSeeder::class);

    expectSingleIndefinitePremium(devClinic());
    expect(devClinic()->financial_module_since->equalTo($recordedSince))->toBeTrue();
});

it('semeia a agenda de demonstração dando Premium à clínica que ainda não tem assinatura, sem duplicá-la ao semear de novo', function (): void {
    $clinic = Clinic::factory()->create();

    $this->seed(DemoAgendaSeeder::class);
    $this->seed(DemoAgendaSeeder::class);

    expectSingleIndefinitePremium($clinic);
});

it('recusa dar o Premium da agenda de demonstração à clínica em teste com mensagem de erro, sem gravar assinatura', function (): void {
    $clinic = Clinic::factory()->trial()->create();

    $this->artisan('db:seed', ['--class' => DemoAgendaSeeder::class])
        ->expectsOutputToContain('está em teste gratuito e não recebe assinatura manual')
        ->assertSuccessful();

    expect(clinicSubscriptionsOf($clinic))->toBeEmpty();
});
