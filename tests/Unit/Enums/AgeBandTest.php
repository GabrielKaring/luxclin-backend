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

describe('AgeBand::label — rótulos do contrato', function (): void {
    it('devolve o rótulo textual esperado para cada faixa', function (AgeBand $band, string $expected): void {
        expect($band->label())->toBe($expected);
    })->with([
        'Under18' => [AgeBand::Under18, '0-17'],
        'From18To24' => [AgeBand::From18To24, '18-24'],
        'From25To34' => [AgeBand::From25To34, '25-34'],
        'From35To44' => [AgeBand::From35To44, '35-44'],
        'From45To54' => [AgeBand::From45To54, '45-54'],
        'From55To64' => [AgeBand::From55To64, '55-64'],
        'From65Up' => [AgeBand::From65Up, '65+'],
    ]);
});

describe('AgeBand::fromLabel — ida e volta com label', function (): void {
    it('recupera o mesmo case a partir do rótulo que ele próprio produz', function (AgeBand $band): void {
        expect(AgeBand::fromLabel($band->label()))->toBe($band);
    })->with(collect(AgeBand::cases())->mapWithKeys(
        fn (AgeBand $band) => [$band->name => [$band]]
    )->all());

    it('devolve null para rótulo desconhecido, sem lançar exceção', function (string $label): void {
        expect(AgeBand::fromLabel($label))->toBeNull();
    })->with([
        'string vazia' => [''],
        'sufixo trocado' => ['65-'],
        'separador errado' => ['18_24'],
        'espaço antes do sinal' => ['65 +'],
        'espaço à esquerda' => [' 0-17'],
        'espaço à direita' => ['0-17 '],
        'faixa que não existe' => ['75-84'],
    ]);
});

describe('AgeBand::forAge e label — consistência nas fronteiras', function (): void {
    it('produz o rótulo do contrato exatamente nas idades de fronteira', function (int $years, string $expectedLabel): void {
        expect(AgeBand::forAge($years)->label())->toBe($expectedLabel);
    })->with([
        '17 cai em 0-17' => [17, '0-17'],
        '18 cai em 18-24' => [18, '18-24'],
        '24 cai em 18-24' => [24, '18-24'],
        '25 cai em 25-34' => [25, '25-34'],
        '64 cai em 55-64' => [64, '55-64'],
        '65 cai em 65+' => [65, '65+'],
    ]);
});

describe('AgeBand — faixas que recebem recomendação', function (): void {
    it('deixa só a faixa de menores fora da recomendação', function (AgeBand $band): void {
        expect($band->receivesRecommendation())->toBe($band !== AgeBand::Under18);
    })->with(collect(AgeBand::cases())->mapWithKeys(
        fn (AgeBand $band) => [$band->name => [$band]]
    )->all());

    it('lista os rótulos recomendáveis na ordem de labels, sem 0-17', function (): void {
        expect(AgeBand::recommendableLabels())->toBe(array_slice(AgeBand::labels(), 1));
    });
});
