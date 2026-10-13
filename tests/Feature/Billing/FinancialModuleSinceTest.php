<?php

declare(strict_types=1);

use App\Enums\ClinicAccessStatus;
use App\Enums\PlanCode;
use App\Enums\TrialFingerprintKind;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Services\Clinic\ClinicTrialService;
use App\Services\Clinic\TrialFingerprintService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

const MODULE_SINCE_CNPJ = '11222333000181';

const MODULE_SINCE_OWNER_EMAIL = 'owner@clinica.com.br';

const MODULE_SINCE_CREATED_AT = '2026-10-10 12:00:00';

const MODULE_SINCE_CHANGED_AT = '2026-10-10 13:00:00';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse(MODULE_SINCE_CREATED_AT, 'UTC'));
    config(['billing.enforce_modules' => true]);
    Notification::fake();
});

function moduleSinceMigration(): object
{
    return require database_path('migrations/2026_10_10_000005_add_financial_module_since_to_clinics_table.php');
}

function moduleSinceAppointment(Clinic $clinic, string $startsAt): void
{
    $start = Carbon::parse($startsAt, 'UTC');

    Appointment::factory()->create(['clinic_id' => $clinic->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addHour()]);
}

it('marca o início do módulo financeiro quando a clínica o ganha, mantém enquanto segue com ele e zera quando o perde', function (Closure $makeClinic, Closure $change, ?string $expectedSince): void {
    $clinic = $makeClinic();
    $this->travelTo(Carbon::parse(MODULE_SINCE_CHANGED_AT, 'UTC'));

    $change($clinic);

    expect($clinic->fresh()->financial_module_since?->toDateTimeString())->toBe($expectedSince);
})->with([
    'concessão do Profissional à clínica sem assinatura' => [
        fn (): Clinic => Clinic::factory()->create(['document' => MODULE_SINCE_CNPJ]),
        fn () => expect(Artisan::call('billing:grant', ['document' => MODULE_SINCE_CNPJ, '--plan' => 'profissional', '--indefinite' => true]))->toBe(0),
        MODULE_SINCE_CHANGED_AT,
    ],
    'concessão do Premium por cima do Profissional' => [
        fn (): Clinic => Clinic::factory()->subscribed(PlanCode::Profissional)->create(['document' => MODULE_SINCE_CNPJ]),
        fn () => expect(Artisan::call('billing:grant', ['document' => MODULE_SINCE_CNPJ, '--plan' => 'premium', '--indefinite' => true]))->toBe(0),
        MODULE_SINCE_CREATED_AT,
    ],
    'revogação da cortesia Profissional' => [
        fn (): Clinic => Clinic::factory()->subscribed(PlanCode::Profissional)->create(['document' => MODULE_SINCE_CNPJ]),
        fn () => expect(Artisan::call('billing:revoke', ['document' => MODULE_SINCE_CNPJ]))->toBe(0),
        null,
    ],
    'início do teste gratuito' => [
        fn (): Clinic => Clinic::factory()->create(['document' => MODULE_SINCE_CNPJ]),
        fn (Clinic $clinic) => app(ClinicTrialService::class)->start($clinic, MODULE_SINCE_OWNER_EMAIL),
        MODULE_SINCE_CHANGED_AT,
    ],
    'teste negado por e-mail que já fez teste em outra clínica' => [
        fn (): Clinic => Clinic::factory()->create(['document' => MODULE_SINCE_CNPJ]),
        function (Clinic $clinic): void {
            app(TrialFingerprintService::class)->remember((string) Str::uuid(), TrialFingerprintKind::Email, MODULE_SINCE_OWNER_EMAIL);
            expect(app(ClinicTrialService::class)->start($clinic, MODULE_SINCE_OWNER_EMAIL)->access_status)->toBe(ClinicAccessStatus::TrialExpired);
        },
        MODULE_SINCE_CHANGED_AT,
    ],
    'conversão do teste para o Essencial' => [
        fn (): Clinic => Clinic::factory()->trial()->create(['document' => MODULE_SINCE_CNPJ]),
        fn () => expect(Artisan::call('clinic:convert-trial', ['document' => MODULE_SINCE_CNPJ, '--plan' => 'essencial', '--indefinite' => true]))->toBe(0),
        null,
    ],
    'conversão do teste para o Profissional' => [
        fn (): Clinic => Clinic::factory()->trial()->create(['document' => MODULE_SINCE_CNPJ]),
        fn () => expect(Artisan::call('clinic:convert-trial', ['document' => MODULE_SINCE_CNPJ, '--plan' => 'profissional', '--indefinite' => true]))->toBe(0),
        MODULE_SINCE_CREATED_AT,
    ],
]);

it('preenche o marco das clínicas existentes com o primeiro atendimento ou a criação, o que vier antes, só para quem tem o módulo financeiro', function (): void {
    $legacyPremium = Clinic::factory()->create(['created_at' => '2026-05-01 10:00:00']);
    ClinicSubscription::factory()->legacy()->create(['clinic_id' => $legacyPremium->id]);
    moduleSinceAppointment($legacyPremium, '2026-06-01 14:00:00');
    moduleSinceAppointment($legacyPremium, '2025-12-01 14:00:00');

    $profissional = Clinic::factory()->create(['created_at' => '2026-04-01 10:00:00']);
    ClinicSubscription::factory()->plan(PlanCode::Profissional)->create(['clinic_id' => $profissional->id]);
    moduleSinceAppointment($profissional, '2026-08-01 14:00:00');

    $trial = Clinic::factory()->trial()->create(['created_at' => '2026-10-01 10:00:00']);
    $trialExpired = Clinic::factory()->trialExpired()->create(['created_at' => '2026-09-01 10:00:00']);

    $essencial = Clinic::factory()->create(['created_at' => '2026-03-01 10:00:00']);
    ClinicSubscription::factory()->plan(PlanCode::Essencial)->create(['clinic_id' => $essencial->id]);

    $endedPremium = Clinic::factory()->create(['created_at' => '2026-02-01 10:00:00']);
    ClinicSubscription::factory()->legacy()->ended()->create(['clinic_id' => $endedPremium->id]);
    moduleSinceAppointment($endedPremium, '2026-02-15 14:00:00');

    $migration = moduleSinceMigration();
    $migration->down();
    $migration->up();

    $since = fn (Clinic $clinic): ?string => $clinic->fresh()->financial_module_since?->toDateTimeString();

    expect([
        'legado Premium' => $since($legacyPremium),
        'Profissional' => $since($profissional),
        'teste' => $since($trial),
        'teste vencido' => $since($trialExpired),
        'Essencial' => $since($essencial),
        'Premium encerrada' => $since($endedPremium),
    ])->toBe([
        'legado Premium' => '2025-12-01 14:00:00',
        'Profissional' => '2026-04-01 10:00:00',
        'teste' => '2026-10-01 10:00:00',
        'teste vencido' => '2026-09-01 10:00:00',
        'Essencial' => null,
        'Premium encerrada' => null,
    ]);
});
