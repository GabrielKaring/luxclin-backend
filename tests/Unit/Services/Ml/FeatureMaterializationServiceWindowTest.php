<?php

declare(strict_types=1);

use App\Repositories\Contracts\FeatureSnapshotRepositoryInterface;
use App\Repositories\Contracts\FeatureSourceRepositoryInterface;
use App\Repositories\Contracts\ProcedureSequenceRepositoryInterface;
use App\Services\Ml\FeatureCompletenessService;
use App\Services\Ml\FeatureMaterializationService;
use App\Services\Ml\ProcedureSequenceMaterializationService;

it('compartilha uma única janela de 365 dias entre as quatro features janeladas', function (): void {
    $service = new FeatureMaterializationService(
        Mockery::mock(FeatureSourceRepositoryInterface::class),
        Mockery::mock(FeatureSnapshotRepositoryInterface::class),
        Mockery::mock(ProcedureSequenceMaterializationService::class),
        Mockery::mock(ProcedureSequenceRepositoryInterface::class),
        Mockery::mock(FeatureCompletenessService::class),
    );

    $method = new ReflectionMethod($service, 'yearlyWindowDays');
    $method->setAccessible(true);

    expect($method->invoke($service))->toBe(365);
});
