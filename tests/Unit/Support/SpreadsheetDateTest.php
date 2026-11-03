<?php

declare(strict_types=1);

use App\Support\SpreadsheetDate;

it('lê a data nos formatos aceitos da planilha', function (string $input): void {
    expect(SpreadsheetDate::parse($input)?->toDateString())->toBe('1990-03-05');
})->with([
    'dd/mm/aaaa' => ['05/03/1990'],
    'd/m/aaaa' => ['5/3/1990'],
    'aaaa-mm-dd' => ['1990-03-05'],
    'com branco nas pontas' => [' 05/03/1990 '],
]);

it('recusa formato fora da lista e data que não existe', function (string $input): void {
    expect(SpreadsheetDate::parse($input))->toBeNull();
})->with([
    '31 de fevereiro' => ['31/02/1990'],
    '31 de fevereiro em ISO' => ['1990-02-31'],
    'mês 13' => ['05/13/1990'],
    'ano com 2 dígitos' => ['05/03/90'],
    'hífen no formato brasileiro' => ['05-03-1990'],
    'texto' => ['ontem'],
    'vazio' => [''],
]);

it('identifica à parte a data com ano de 2 dígitos', function (string $input, bool $expected): void {
    expect(SpreadsheetDate::hasTwoDigitYear($input))->toBe($expected);
})->with([
    ['05/03/90', true],
    ['5/3/90', true],
    ['05/03/1990', false],
    ['1990-03-05', false],
]);
