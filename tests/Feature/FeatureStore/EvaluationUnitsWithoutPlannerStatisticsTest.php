<?php

declare(strict_types=1);

use App\Models\Clinic;
use Carbon\CarbonImmutable;
use Database\Seeders\MlEvaluationHistorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

const UNSTATISTICAL_TOKEN = 'internal-feature-store-secret-token';

const UNSTATISTICAL_CUTOFF = '2026-04-18';

const UNSTATISTICAL_ROUTE_FLOOR = 10;

const UNSTATISTICAL_TABLES = ['appointments', 'users', 'procedures', 'model_has_roles'];

function forgetPlannerStatistics(): void
{
    $tables = '{'.implode(',', UNSTATISTICAL_TABLES).'}';

    DB::statement('delete from pg_statistic where starelid = any(?::regclass[])', [$tables]);
    DB::statement('update pg_class set reltuples = -1, relpages = 0 where oid = any(?::regclass[])', [$tables]);
}

beforeEach(function (): void {
    config([
        'ml.internal_token' => UNSTATISTICAL_TOKEN,
        'ml.evaluation_min_units' => UNSTATISTICAL_ROUTE_FLOOR,
    ]);
    $this->travelTo(CarbonImmutable::parse('2026-11-04 12:00:00'));
});

it('responde às três clínicas sintéticas em menos de 2 s sem estatísticas do planner', function (): void {
    $this->seed(MlEvaluationHistorySeeder::class);
    $this->artisan('ml:build-features', ['--date' => UNSTATISTICAL_CUTOFF])->assertSuccessful();

    forgetPlannerStatistics();
    DB::statement("set local statement_timeout = '2s'");

    $this->withoutExceptionHandling();

    $units = Clinic::query()->pluck('id')->map(fn (string $clinicId): int => count($this->getJson(
        '/api/internal/feature-store/evaluation-units?feature_date='.UNSTATISTICAL_CUTOFF,
        ['Authorization' => 'Bearer '.UNSTATISTICAL_TOKEN, 'X-Tenant-Id' => $clinicId],
    )->assertOk()->json('units')));

    expect($units)->toHaveCount(3)
        ->each->toBeGreaterThanOrEqual(UNSTATISTICAL_ROUTE_FLOOR);
});
