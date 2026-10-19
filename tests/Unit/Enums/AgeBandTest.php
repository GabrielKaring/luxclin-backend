<?php

declare(strict_types=1);

use App\Enums\AgeBand;

it('resolve cada fronteira entre faixas para a faixa correta', function (int $years, AgeBand $expected): void {
    expect(AgeBand::forAge($years))->toBe($expected);
})->with([
    '17 ainda é menor' => [17, AgeBand::Under18],
    '18 já entra na primeira faixa' => [18, AgeBand::From18To24],
    '25 já é 25-34' => [25, AgeBand::From25To34],
    '35 já é 35-44' => [35, AgeBand::From35To44],
    '45 já é 45-54' => [45, AgeBand::From45To54],
    '55 já é 55-64' => [55, AgeBand::From55To64],
    '65 já é 65+' => [65, AgeBand::From65Up],
]);

it('expõe os rótulos do contrato na ordem das faixas', function (): void {
    expect(AgeBand::labels())->toBe(['0-17', '18-24', '25-34', '35-44', '45-54', '55-64', '65+']);
});

it('recupera o mesmo case a partir do rótulo que ele próprio produz', function (): void {
    foreach (AgeBand::cases() as $band) {
        expect(AgeBand::fromLabel($band->label()))->toBe($band);
    }
});

it('devolve null para rótulo desconhecido, sem lançar exceção', function (): void {
    expect(AgeBand::fromLabel('65 +'))->toBeNull();
});

it('lista os rótulos recomendáveis na ordem de labels, sem 0-17', function (): void {
    expect(AgeBand::recommendableLabels())->toBe(array_slice(AgeBand::labels(), 1));
});
