<?php

declare(strict_types=1);

use App\Enums\FeatureName;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\MlEvaluationHistorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

const SYNTHETIC_HISTORY_TOKEN = 'internal-feature-store-secret-token';

const SYNTHETIC_HISTORY_TODAY = '2026-11-04 12:00:00';

const SYNTHETIC_HISTORY_CUTOFF = '2026-04-18';

const SYNTHETIC_HISTORY_ML_MIN_UNITS = 30;

const SYNTHETIC_HISTORY_ROUTE_FLOOR = 10;

function syntheticHistoryUnits(string $clinicId, string $featureDate): array
{
    return test()->getJson(
        '/api/internal/feature-store/evaluation-units?feature_date='.$featureDate,
        ['Authorization' => 'Bearer '.SYNTHETIC_HISTORY_TOKEN, 'X-Tenant-Id' => $clinicId],
    )->assertOk()->json();
}

function syntheticHistoryCounts(): array
{
    return [
        'clinics' => Clinic::withTrashed()->count(),
        'users' => User::withTrashed()->count(),
        'appointments' => Appointment::withTrashed()->count(),
    ];
}

beforeEach(function (): void {
    config([
        'ml.internal_token' => SYNTHETIC_HISTORY_TOKEN,
        'ml.evaluation_min_units' => SYNTHETIC_HISTORY_ROUTE_FLOOR,
    ]);
    $this->travelTo(CarbonImmutable::parse(SYNTHETIC_HISTORY_TODAY));
});

it('anuncia T como hoje menos 200 dias e entrega, materializado em T, duas clínicas avaliáveis pelo ML e uma entre o piso da rota e o mínimo do ML, com paciente sem faixa etária', function (): void {
    $this->artisan('db:seed', ['--class' => MlEvaluationHistorySeeder::class])
        ->expectsOutputToContain('T: '.SYNTHETIC_HISTORY_CUTOFF)
        ->assertSuccessful();
    $this->artisan('ml:build-features', ['--date' => SYNTHETIC_HISTORY_CUTOFF])->assertSuccessful();

    $responses = Clinic::query()->pluck('id')
        ->map(fn (string $clinicId): array => syntheticHistoryUnits($clinicId, SYNTHETIC_HISTORY_CUTOFF));

    expect($responses)->toHaveCount(3)
        ->and($responses->every(fn (array $body): bool => $body['suppressed'] === false))->toBeTrue();

    [$large, $small] = $responses->partition(fn (array $body): bool => count($body['units']) >= SYNTHETIC_HISTORY_ML_MIN_UNITS);

    expect($large)->toHaveCount(2)
        ->and(count($small->sole()['units']))->toBeGreaterThanOrEqual(SYNTHETIC_HISTORY_ROUTE_FLOOR)->toBeLessThan(SYNTHETIC_HISTORY_ML_MIN_UNITS)
        ->and($large->contains(fn (array $body): bool => collect($body['units'])
            ->contains(fn (array $unit): bool => ($unit['values'][FeatureName::AgeBandYears->value] ?? null) === null)))->toBeTrue();
});

it('grava e-mails de clínica e de usuária só no domínio reservado .test', function (): void {
    $this->seed(MlEvaluationHistorySeeder::class);

    $emails = User::query()->pluck('email')->merge(Clinic::query()->pluck('email'))->filter();

    expect($emails)->not->toBeEmpty()
        ->and($emails->reject(fn (string $email): bool => str_ends_with($email, '.test'))->all())->toBe([]);
});

it('cria as clínicas sintéticas sem comissão e não grava comissão nenhuma', function (): void {
    $this->seed(MlEvaluationHistorySeeder::class);

    expect(Clinic::query()->pluck('uses_commission')->all())->toBe([false, false, false])
        ->and(Commission::query()->count())->toBe(0);
});

it('não grava nada quando semeado de novo sobre o histórico já existente', function (): void {
    $this->seed(MlEvaluationHistorySeeder::class);
    $before = syntheticHistoryCounts();

    expect(fn () => $this->seed(MlEvaluationHistorySeeder::class))->toThrow(RuntimeException::class, 'já existem')
        ->and(syntheticHistoryCounts())->toBe($before);
});

it('recusa rodar em produção sem gravar nada', function (): void {
    $before = syntheticHistoryCounts();
    app()->detectEnvironment(fn (): string => 'production');

    expect(fn () => $this->artisan('db:seed', ['--class' => MlEvaluationHistorySeeder::class, '--force' => true])->run())
        ->toThrow(RuntimeException::class, 'não roda em produção')
        ->and(syntheticHistoryCounts())->toBe($before);
});
