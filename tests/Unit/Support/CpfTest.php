<?php

declare(strict_types=1);

use App\Support\Cpf;

it('devolve os dígitos do CPF válido vindo da planilha, com ou sem máscara', function (string $input, string $expected): void {
    expect(Cpf::fromSpreadsheet($input))->toBe($expected);
})->with([
    'mascarado' => ['529.982.247-25', '52998224725'],
    'só dígitos' => ['52998224725', '52998224725'],
    'dez dígitos com o zero cortado' => ['1234567890', '01234567890'],
    'nove dígitos com os zeros cortados' => ['123456797', '00123456797'],
]);

it('recusa o CPF vindo da planilha que não confere', function (string $input): void {
    expect(Cpf::fromSpreadsheet($input))->toBeNull();
})->with([
    'dez dígitos cujo dígito verificador não confere' => ['1234567891'],
    'oito dígitos, mesmo que os zeros formassem um CPF válido' => ['12345601'],
    'onze dígitos inválidos' => ['52998224726'],
    'vazio' => [''],
]);

it('recusa o CPF que a planilha converteu em notação científica, mesmo que os dígitos completados com zeros formem um CPF válido', function (string $input): void {
    expect(Cpf::fromSpreadsheet($input))->toBeNull();
})->with(['1,000063E+10', '1,000399E+10', '1,000497E+10', '1.000063E+10']);
