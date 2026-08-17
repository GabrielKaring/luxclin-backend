<?php

declare(strict_types=1);

use App\Rules\ValidCnpj;
use App\Support\Cnpj;

function cnpjFailure(mixed $value): ?string
{
    $message = null;

    (new ValidCnpj)->validate('cnpj', $value, function (string $error) use (&$message): void {
        $message = $error;
    });

    return $message;
}

it('aceita CNPJ numérico com dígitos verificadores corretos, com ou sem máscara', function (string $value): void {
    expect(cnpjFailure($value))->toBeNull();
})->with(['11222333000181', '11.222.333/0001-81', '79940819000199']);

it('aceita CNPJ alfanumérico, que é o formato emitido desde julho de 2026', function (string $value): void {
    expect(cnpjFailure($value))->toBeNull();
})->with(['12ABC34501DE35', '12.ABC.345/01DE-35', '12abc34501de35']);

it('rejeita CNPJ com dígito verificador errado', function (string $value): void {
    // A regra emite o placeholder cru: quem o substitui é o validator do framework.
    expect(cnpjFailure($value))->toBe('O :attribute informado não é um CNPJ válido.');
})->with(['11222333000180', '11222333000191', '12ABC34501DE34', '12ABC34501DE30']);

it('rejeita letra na posição dos dígitos verificadores', function (string $value): void {
    expect(cnpjFailure($value))->not->toBeNull();
})->with(['12ABC34501DEA5', '12ABC34501DE3A', '112223330001A1']);

it('rejeita caractere fora de letras e dígitos', function (string $value): void {
    expect(cnpjFailure($value))->not->toBeNull();
})->with(['12ÁBC34501DE35', '12-BC34501DE35']);

it('rejeita CNPJ com todos os caracteres iguais', function (string $value): void {
    expect(cnpjFailure($value))->not->toBeNull();
})->with(['00000000000000', '11111111111111', '99999999999999']);

it('rejeita valor que não tem catorze caracteres', function (mixed $value): void {
    expect(cnpjFailure($value))->not->toBeNull();
})->with(['1122233300018', '112223330001812', '12ABC34501DE3', '', 12345, null]);

it('descarta a máscara e normaliza a caixa, preservando as letras', function (): void {
    expect(Cnpj::normalize('12.abc.345/01de-35'))->toBe('12ABC34501DE35')
        ->and(Cnpj::normalize('11.222.333/0001-81'))->toBe('11222333000181')
        ->and(Cnpj::normalize(null))->toBe('');
});

it('aplica a máscara visual ao CNPJ completo', function (string $value, string $masked): void {
    expect(Cnpj::format($value))->toBe($masked);
})->with([
    ['11222333000181', '11.222.333/0001-81'],
    ['12ABC34501DE35', '12.ABC.345/01DE-35'],
]);

it('devolve o valor original quando não há catorze caracteres para mascarar', function (): void {
    expect(Cnpj::format('1122233'))->toBe('1122233');
});
