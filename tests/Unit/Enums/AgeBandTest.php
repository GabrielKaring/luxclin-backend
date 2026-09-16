<?php

declare(strict_types=1);

use App\Enums\AgeBand;

describe('AgeBand::forAge — fronteiras das faixas', function (): void {
    it('resolve cada fronteira entre décadas para a faixa correta', function (int $years, AgeBand $expected): void {
        expect(AgeBand::forAge($years))->toBe($expected);
    })->with([
        '17 ainda é menor' => [17, AgeBand::Under18],
        '18 já entra na primeira faixa' => [18, AgeBand::From18To24],
        '24 ainda é 18-24' => [24, AgeBand::From18To24],
        '25 já é 25-34' => [25, AgeBand::From25To34],
        '34 ainda é 25-34' => [34, AgeBand::From25To34],
        '35 já é 35-44' => [35, AgeBand::From35To44],
        '44 ainda é 35-44' => [44, AgeBand::From35To44],
        '45 já é 45-54' => [45, AgeBand::From45To54],
        '54 ainda é 45-54' => [54, AgeBand::From45To54],
        '55 já é 55-64' => [55, AgeBand::From55To64],
        '64 ainda é 55-64' => [64, AgeBand::From55To64],
        '65 já é 65+' => [65, AgeBand::From65Up],
    ]);

    it('mantém idade bem acima do teto na faixa 65+', function (): void {
        expect(AgeBand::forAge(90))->toBe(AgeBand::From65Up);
    });

    it('resolve idade zero como Under18', function (): void {
        expect(AgeBand::forAge(0))->toBe(AgeBand::Under18);
    });
});

it('atribui a Under18 o valor 0, distinto do null usado para idade desconhecida', function (): void {
    expect(AgeBand::Under18->value)->toBe(0)
        ->and(AgeBand::Under18->value)->not->toBeNull();
});
