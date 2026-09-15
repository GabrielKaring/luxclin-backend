<?php

declare(strict_types=1);

use App\Repositories\Contracts\FeatureSnapshotRepositoryInterface;
use App\Repositories\Contracts\FeatureSourceRepositoryInterface;
use App\Services\Ml\FeatureMaterializationService;

it('compartilha uma única janela de 365 dias entre as quatro features janeladas', function (): void {
    $service = new FeatureMaterializationService(
        Mockery::mock(FeatureSourceRepositoryInterface::class),
        Mockery::mock(FeatureSnapshotRepositoryInterface::class),
    );

    $method = new ReflectionMethod($service, 'yearlyWindowDays');
    $method->setAccessible(true);

    expect($method->invoke($service))->toBe(365);
});
