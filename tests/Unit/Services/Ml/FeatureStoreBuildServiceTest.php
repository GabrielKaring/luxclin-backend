<?php

declare(strict_types=1);

use App\DTOs\Ml\FeatureCompletenessData;
use App\Enums\ClinicAccessStatus;
use App\Models\Clinic;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\FeatureSnapshotRepositoryInterface;
use App\Services\Billing\EntitlementService;
use App\Services\Clinic\ClinicAccess;
use App\Services\Clinic\ClinicAccessService;
use App\Services\Ml\FeatureMaterializationService;
use App\Services\Ml\FeatureStoreBuildService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

function fullMeasure(): FeatureCompletenessData
{
    return new FeatureCompletenessData(
        measuredClients: 1,
        skippedClients: 0,
        filledValues: 5,
        totalValues: 5,
    );
}

function brokenMeasure(): FeatureCompletenessData
{
    return new FeatureCompletenessData(
        measuredClients: 1,
        skippedClients: 0,
        filledValues: 3,
        totalValues: 5,
        nullsByFeature: ['revenue_365d' => 1, 'distinct_procedures_lifetime' => 1],
    );
}

beforeEach(function (): void {
    $this->featureDate = CarbonImmutable::parse('2026-06-15');
    $this->clinics = Mockery::mock(ClinicRepositoryInterface::class);
    $this->materialization = Mockery::mock(FeatureMaterializationService::class);
    $entitlements = Mockery::mock(EntitlementService::class);
    $access = Mockery::mock(ClinicAccessService::class);
    $this->service = new FeatureStoreBuildService(
        $this->clinics,
        $this->materialization,
        $entitlements,
        $access,
        Mockery::mock(FeatureSnapshotRepositoryInterface::class),
    );

    $this->clinics->shouldReceive('find')->andReturn(new Clinic);
    $entitlements->shouldReceive('hasModule')->andReturnTrue();
    $access->shouldReceive('accessOf')->andReturn(new ClinicAccess(ClinicAccessStatus::Active));

    config(['ml.min_completeness' => 0.8, 'ml.min_history_days' => 90]);
});

it('não interrompe a varredura quando uma clínica fica abaixo do piso de completude', function (): void {
    $this->clinics->shouldReceive('activeIds')->andReturn(['clinic-a', 'clinic-b']);

    $this->materialization->shouldReceive('materializeForClinic')
        ->with('clinic-a', $this->featureDate, 90)
        ->andReturn(brokenMeasure());

    $this->materialization->shouldReceive('materializeForClinic')
        ->with('clinic-b', $this->featureDate, 90)
        ->andReturn(fullMeasure());

    $result = $this->service->buildForDate($this->featureDate);

    expect($result->clinicsCount())->toBe(2)
        ->and($result->brokenClinicIds())->toBe(['clinic-a']);
});

it('loga warning com nulls_by_feature quando a completude fica abaixo do piso', function (): void {
    Log::spy();

    $this->clinics->shouldReceive('activeIds')->andReturn(['clinic-a']);
    $this->materialization->shouldReceive('materializeForClinic')
        ->with('clinic-a', $this->featureDate, 90)
        ->andReturn(brokenMeasure());

    $this->service->buildForDate($this->featureDate);

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => $context['nulls_by_feature'] === [
            'revenue_365d' => 1,
            'distinct_procedures_lifetime' => 1,
        ]);

    Log::shouldNotHaveReceived('info');
});

it('loga info sem nulls_by_feature quando a completude fica acima do piso', function (): void {
    Log::spy();

    $this->clinics->shouldReceive('activeIds')->andReturn(['clinic-a']);
    $this->materialization->shouldReceive('materializeForClinic')
        ->with('clinic-a', $this->featureDate, 90)
        ->andReturn(fullMeasure());

    $this->service->buildForDate($this->featureDate);

    Log::shouldHaveReceived('info')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => ! array_key_exists('nulls_by_feature', $context));

    Log::shouldNotHaveReceived('warning');
});
