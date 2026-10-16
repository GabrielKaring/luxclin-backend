<?php

declare(strict_types=1);

use App\Enums\ClinicAccessStatus;
use App\Enums\PlanCode;
use App\Enums\TrialFingerprintKind;
use App\Models\Clinic;
use App\Models\ClinicRegistrationIntent;
use App\Models\ClinicSubscription;
use App\Services\Clinic\ClinicProvisioningService;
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

const MODULE_SINCE_REGAINED_AT = '2026-10-10 14:00:00';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse(MODULE_SINCE_CREATED_AT, 'UTC'));
    config(['billing.enforce_modules' => true]);
    Notification::fake();
});

function moduleSinceMigration(): object
{
    return require database_path('migrations/2026_10_10_000005_add_financial_module_since_to_clinics_table.php');
}

function moduleSinceProvision(array $options): Clinic
{
    expect(Artisan::call('clinic:provision', array_merge([
        'name' => 'Clínica Bem Estar',
        'document' => MODULE_SINCE_CNPJ,
        'owner-name' => 'Ana Dona',
        'owner-email' => MODULE_SINCE_OWNER_EMAIL,
    ], $options)))->toBe(0);

    return Clinic::query()->where('document', MODULE_SINCE_CNPJ)->sole();
}

function moduleSinceCommand(string $command, array $options = []): void
{
    expect(Artisan::call($command, array_merge(['document' => MODULE_SINCE_CNPJ], $options)))->toBe(0);
}

function moduleSinceAt(string $moment): void
{
    test()->travelTo(Carbon::parse($moment, 'UTC'));
}

function moduleSinceOf(Clinic $clinic): ?string
{
    return $clinic->fresh()->financial_module_since?->toDateTimeString();
}

it('deixa sem marco a clínica que nasce com o módulo financeiro e marca o instante da criação na que nasce sem ele', function (Closure $birth, ?string $expectedSince): void {
    expect(moduleSinceOf($birth()))->toBe($expectedSince);
})->with([
    'provisionada no Profissional' => [
        fn (): Clinic => moduleSinceProvision(['--plan' => 'profissional', '--indefinite' => true]),
        null,
    ],
    'provisionada no Premium' => [
        fn (): Clinic => moduleSinceProvision(['--plan' => 'premium', '--indefinite' => true]),
        null,
    ],
    'provisionada em teste gratuito' => [
        fn (): Clinic => moduleSinceProvision(['--trial' => true]),
        null,
    ],
    'provisionada em teste negado por e-mail que já fez teste em outra clínica' => [
        function (): Clinic {
            app(TrialFingerprintService::class)->remember((string) Str::uuid(), TrialFingerprintKind::Email, MODULE_SINCE_OWNER_EMAIL);
            $clinic = moduleSinceProvision(['--trial' => true]);
            expect($clinic->access_status)->toBe(ClinicAccessStatus::TrialExpired);

            return $clinic;
        },
        null,
    ],
    'confirmada pelo cadastro público' => [
        function (): Clinic {
            $intent = ClinicRegistrationIntent::factory()->create(['clinic_name' => 'Clínica do Cadastro']);
            app(ClinicProvisioningService::class)->provisionConfirmedRegistration($intent);

            return Clinic::query()->where('name', 'Clínica do Cadastro')->sole();
        },
        null,
    ],
    'provisionada no Essencial' => [
        fn (): Clinic => moduleSinceProvision(['--plan' => 'essencial', '--indefinite' => true]),
        MODULE_SINCE_CREATED_AT,
    ],
    'provisionada no Essencial com a limitação de módulos desligada' => [
        function (): Clinic {
            config(['billing.enforce_modules' => false]);

            return moduleSinceProvision(['--plan' => 'essencial', '--indefinite' => true]);
        },
        MODULE_SINCE_CREATED_AT,
    ],
]);

it('mantém o marco enquanto a clínica segue com o módulo financeiro e grava o instante de cada perda ou ganho, sem nunca voltar a ficar sem marco', function (array $birth, Closure $change, ?string $expectedSince): void {
    moduleSinceProvision($birth);
    moduleSinceAt(MODULE_SINCE_CHANGED_AT);

    $change();

    expect(moduleSinceOf(Clinic::query()->where('document', MODULE_SINCE_CNPJ)->sole()))->toBe($expectedSince);
})->with([
    'Premium por cima do Profissional' => [
        ['--plan' => 'profissional', '--indefinite' => true],
        fn () => moduleSinceCommand('billing:grant', ['--plan' => 'premium', '--indefinite' => true]),
        null,
    ],
    'conversão do teste para o Profissional' => [
        ['--trial' => true],
        fn () => moduleSinceCommand('clinic:convert-trial', ['--plan' => 'profissional', '--indefinite' => true]),
        null,
    ],
    'revogação da cortesia Profissional' => [
        ['--plan' => 'profissional', '--indefinite' => true],
        fn () => moduleSinceCommand('billing:revoke'),
        MODULE_SINCE_CHANGED_AT,
    ],
    'Essencial por cima do Premium' => [
        ['--plan' => 'premium', '--indefinite' => true],
        fn () => moduleSinceCommand('billing:grant', ['--plan' => 'essencial', '--indefinite' => true]),
        MODULE_SINCE_CHANGED_AT,
    ],
    'conversão do teste para o Essencial' => [
        ['--trial' => true],
        fn () => moduleSinceCommand('clinic:convert-trial', ['--plan' => 'essencial', '--indefinite' => true]),
        MODULE_SINCE_CHANGED_AT,
    ],
    'Profissional por cima do Essencial' => [
        ['--plan' => 'essencial', '--indefinite' => true],
        fn () => moduleSinceCommand('billing:grant', ['--plan' => 'profissional', '--indefinite' => true]),
        MODULE_SINCE_CHANGED_AT,
    ],
    'revogação seguida de nova concessão do Profissional' => [
        ['--plan' => 'profissional', '--indefinite' => true],
        function (): void {
            moduleSinceCommand('billing:revoke');
            moduleSinceAt(MODULE_SINCE_REGAINED_AT);
            moduleSinceCommand('billing:grant', ['--plan' => 'profissional', '--indefinite' => true]);
        },
        MODULE_SINCE_REGAINED_AT,
    ],
]);

it('deixa sem marco as clínicas existentes que têm o módulo financeiro e marca o instante da migração nas que não têm', function (): void {
    $legacyPremium = Clinic::factory()->create(['created_at' => '2026-05-01 10:00:00']);
    ClinicSubscription::factory()->legacy()->create(['clinic_id' => $legacyPremium->id]);

    $profissional = Clinic::factory()->create(['created_at' => '2026-04-01 10:00:00']);
    ClinicSubscription::factory()->plan(PlanCode::Profissional)->create(['clinic_id' => $profissional->id]);

    $trial = Clinic::factory()->trial()->create(['created_at' => '2026-10-01 10:00:00']);
    $trialExpired = Clinic::factory()->trialExpired()->create(['created_at' => '2026-09-01 10:00:00']);

    $essencial = Clinic::factory()->create(['created_at' => '2026-03-01 10:00:00']);
    ClinicSubscription::factory()->plan(PlanCode::Essencial)->create(['clinic_id' => $essencial->id]);

    $endedPremium = Clinic::factory()->create(['created_at' => '2026-02-01 10:00:00']);
    ClinicSubscription::factory()->legacy()->ended()->create(['clinic_id' => $endedPremium->id]);

    $migration = moduleSinceMigration();
    $migration->down();
    $migration->up();

    expect([
        'legado Premium' => moduleSinceOf($legacyPremium),
        'Profissional' => moduleSinceOf($profissional),
        'teste' => moduleSinceOf($trial),
        'teste vencido' => moduleSinceOf($trialExpired),
        'Essencial' => moduleSinceOf($essencial),
        'Premium encerrada' => moduleSinceOf($endedPremium),
    ])->toBe([
        'legado Premium' => null,
        'Profissional' => null,
        'teste' => null,
        'teste vencido' => null,
        'Essencial' => MODULE_SINCE_CREATED_AT,
        'Premium encerrada' => MODULE_SINCE_CREATED_AT,
    ]);
});
