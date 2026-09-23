<?php

declare(strict_types=1);

use App\DTOs\Ml\FeatureCompletenessData;

it('devolve todos os contadores zerados e fração nula para a medida vazia', function (): void {
    $empty = FeatureCompletenessData::empty();

    expect($empty->measuredClients)->toBe(0)
        ->and($empty->skippedClients)->toBe(0)
        ->and($empty->filledValues)->toBe(0)
        ->and($empty->totalValues)->toBe(0)
        ->and($empty->nullsByFeature)->toBe([])
        ->and($empty->fraction())->toBeNull();
});

it('soma os contadores de dois blocos e mescla nullsByFeature por chave, presente só de um lado ou dos dois', function (): void {
    $first = new FeatureCompletenessData(
        measuredClients: 3,
        skippedClients: 1,
        filledValues: 10,
        totalValues: 15,
        nullsByFeature: ['revenue_365d' => 2, 'avg_ticket_365d' => 1],
    );

    $second = new FeatureCompletenessData(
        measuredClients: 5,
        skippedClients: 2,
        filledValues: 20,
        totalValues: 25,
        nullsByFeature: ['avg_ticket_365d' => 3, 'distinct_procedures_lifetime' => 4],
    );

    $sum = $first->plus($second);

    expect($sum->measuredClients)->toBe(8)
        ->and($sum->skippedClients)->toBe(3)
        ->and($sum->filledValues)->toBe(30)
        ->and($sum->totalValues)->toBe(40)
        ->and($sum->nullsByFeature)->toBe([
            'revenue_365d' => 2,
            'avg_ticket_365d' => 4,
            'distinct_procedures_lifetime' => 4,
        ]);
});
