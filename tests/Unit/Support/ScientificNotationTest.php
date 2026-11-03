<?php

declare(strict_types=1);

use App\Support\ScientificNotation;

it('reconhece o número que a planilha converteu em notação científica', function (string $value): void {
    expect(ScientificNotation::matches($value))->toBeTrue();
})->with([
    'vírgula decimal e expoente positivo' => ['1,000063E+10'],
    'ponto decimal e expoente positivo' => ['5.54899E+12'],
    'e minúsculo sem sinal' => ['5.5e12'],
    'expoente negativo' => ['1,5E-3'],
]);

it('não confunde com notação científica o valor que só contém a letra e', function (string $value): void {
    expect(ScientificNotation::matches($value))->toBeFalse();
})->with([
    'CPF mascarado' => ['529.982.247-25'],
    'endereço com número e letra' => ['Rua 7 de Setembro, 3E'],
    'texto' => ['Ester'],
]);
