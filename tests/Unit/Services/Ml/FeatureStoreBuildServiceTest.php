<?php

declare(strict_types=1);

use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Services\Ml\FeatureCompletenessService;
use App\Services\Ml\FeatureMaterializationService;
use App\Services\Ml\FeatureStoreBuildService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

function fullFeatureRow(string $clientId): array
{
    return [
        'client_id' => $clientId,
        'history_days' => 200,
        'feature_values' => array_fill_keys(
            array_map(
                fn (App\Enums\FeatureName $feature): string => $feature->value,
                App\Enums\FeatureName::alwaysFilled(),
            ),
            1.0,
        ),
    ];
}

function brokenFeatureRow(string $clientId): array
{
    $row = fullFeatureRow($clientId);
    $row['feature_values'][App\Enums\FeatureName::Revenue365d->value] = null;
    $row['feature_values'][App\Enums\FeatureName::DistinctProceduresLifetime->value] = null;

    return $row;
}

beforeEach(function (): void {
    $this->featureDate = CarbonImmutable::parse('2026-06-15');
    $this->clinics = Mockery::mock(ClinicRepositoryInterface::class);
    $this->materialization = Mockery::mock(FeatureMaterializationService::class);
    $this->service = new FeatureStoreBuildService($this->clinics, $this->materialization, new FeatureCompletenessService);

    config(['ml.min_completeness' => 0.8, 'ml.min_history_days' => 90]);
});

it('não interrompe a varredura quando uma clínica fica abaixo do piso de completude', function (): void {
    $this->clinics->shouldReceive('activeIds')->andReturn(['clinic-a', 'clinic-b']);

    $this->materialization->shouldReceive('materializeForClinic')
        ->with('clinic-a', $this->featureDate)
        ->andReturn([brokenFeatureRow('client-1')]);

    $this->materialization->shouldReceive('materializeForClinic')
        ->with('clinic-b', $this->featureDate)
        ->andReturn([fullFeatureRow('client-2')]);

    $result = $this->service->buildForDate($this->featureDate);

    expect($result->clinicsCount())->toBe(2)
        ->and($result->brokenClinicIds())->toBe(['clinic-a']);
});

it('loga warning com nulls_by_feature quando a completude fica abaixo do piso', function (): void {
    Log::spy();

    $this->clinics->shouldReceive('activeIds')->andReturn(['clinic-a']);
    $this->materialization->shouldReceive('materializeForClinic')
        ->andReturn([brokenFeatureRow('client-1')]);

    $this->service->buildForDate($this->featureDate);

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => $context['nulls_by_feature'] === [
            App\Enums\FeatureName::Revenue365d->value => 1,
            App\Enums\FeatureName::DistinctProceduresLifetime->value => 1,
        ]);

    Log::shouldNotHaveReceived('info');
});

it('loga info sem nulls_by_feature quando a completude fica acima do piso', function (): void {
    Log::spy();

    $this->clinics->shouldReceive('activeIds')->andReturn(['clinic-a']);
    $this->materialization->shouldReceive('materializeForClinic')
        ->andReturn([fullFeatureRow('client-1')]);

    $this->service->buildForDate($this->featureDate);

    Log::shouldHaveReceived('info')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => ! array_key_exists('nulls_by_feature', $context));

    Log::shouldNotHaveReceived('warning');
});
