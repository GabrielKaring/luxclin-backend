<?php

declare(strict_types=1);

use App\Enums\Gender;

it('reconhece o gênero escrito na planilha sem diferença de caixa ou acento', function (string $input, Gender $expected): void {
    expect(Gender::fromSpreadsheet($input))->toBe($expected);
})->with([
    ['F', Gender::Female],
    ['fem', Gender::Female],
    ['FEMININO', Gender::Female],
    ['m', Gender::Male],
    ['Masc', Gender::Male],
    [' masculino ', Gender::Male],
    ['O', Gender::Other],
    ['OUTRO', Gender::Other],
    ['Fêminino', Gender::Female],
]);

it('não reconhece valor fora da lista', function (string $input): void {
    expect(Gender::fromSpreadsheet($input))->toBeNull();
})->with(['X', 'Mulher', 'Não informado', '']);
