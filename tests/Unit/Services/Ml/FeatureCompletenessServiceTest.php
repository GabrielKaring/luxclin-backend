<?php

declare(strict_types=1);

use App\Enums\FeatureName;
use App\Services\Ml\FeatureCompletenessService;

function completenessRow(int $historyDays, array $overrides = []): array
{
    $filled = array_fill_keys(
        array_map(fn (FeatureName $feature): string => $feature->value, FeatureName::alwaysFilled()),
        1.0,
    );

    return [
        'history_days' => $historyDays,
        'feature_values' => array_merge($filled, $overrides),
    ];
}

beforeEach(function (): void {
    $this->service = new FeatureCompletenessService;
});

it('ignora features fora do conjunto sempre preenchido no denominador da completude', function (): void {
    $measure = $this->service->measure([
        completenessRow(200, [
            FeatureName::AgeBandYears->value => null,
            'procedure_abc_count' => null,
        ]),
    ], minHistoryDays: 90);

    expect($measure->measuredClients)->toBe(1)
        ->and($measure->totalValues)->toBe(count(FeatureName::alwaysFilled()))
        ->and($measure->fraction())->toBe(1.0)
        ->and($measure->nullsByFeature)->toBe([]);
});

it('não conta cliente abaixo do histórico mínimo na medida', function (): void {
    $measure = $this->service->measure([
        completenessRow(10),
        completenessRow(200),
    ], minHistoryDays: 90);

    expect($measure->measuredClients)->toBe(1)
        ->and($measure->skippedClients)->toBe(1)
        ->and($measure->totalValues)->toBe(count(FeatureName::alwaysFilled()));
});

it('nomeia a feature cobrada que veio nula em nullsByFeature', function (): void {
    $measure = $this->service->measure([
        completenessRow(200, [FeatureName::Revenue365d->value => null]),
    ], minHistoryDays: 90);

    expect($measure->nullsByFeature)->toBe([FeatureName::Revenue365d->value => 1]);
});

it('devolve fração nula quando nenhum cliente tem histórico suficiente para medir', function (): void {
    $measure = $this->service->measure([
        completenessRow(5),
    ], minHistoryDays: 90);

    expect($measure->measuredClients)->toBe(0)
        ->and($measure->fraction())->toBeNull()
        ->and($measure->isBelow(0.8))->toBeFalse();
});
