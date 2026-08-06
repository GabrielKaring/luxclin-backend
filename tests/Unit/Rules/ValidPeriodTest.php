<?php

declare(strict_types=1);

use App\Rules\ValidPeriod;

/*
|--------------------------------------------------------------------------
| ValidPeriod (LUX-164)
|--------------------------------------------------------------------------
|
| Período de competência YYYY-MM. O mês precisa ser um mês de verdade (01 a
| 12): um regex de dois dígitos aceitava 2026-13 e 2026-00, que chegavam ao
| Service e devolviam lista vazia em vez de 422.
|
*/

/** Devolve a mensagem de falha da Rule, ou null quando o valor é aceito. */
function validPeriodFailure(mixed $value): ?string
{
    $message = null;

    (new ValidPeriod)->validate('period', $value, function (string $error) use (&$message): void {
        $message = $error;
    });

    return $message;
}

it('aceita um período com mês dentro da faixa', function (string $value): void {
    expect(validPeriodFailure($value))->toBeNull();
})->with(['2026-01', '2026-05', '2026-12', '2000-02', '1999-09', '2026-10']);

it('rejeita o mês fora da faixa de 01 a 12', function (string $value): void {
    expect(validPeriodFailure($value))->toBe('O período deve estar no formato YYYY-MM (ex.: 2026-05).');
})->with(['2026-00', '2026-13', '2026-19', '2026-99']);

it('rejeita formatos que não são YYYY-MM', function (mixed $value): void {
    expect(validPeriodFailure($value))->not->toBeNull();
})->with([
    '2026/05',
    '05-2026',
    'maio',
    '2026-5',
    '26-05',
    '2026-05-01',
    ' 2026-05',
    '2026-05 ',
    '',
]);

it('rejeita valores que não são string', function (mixed $value): void {
    expect(validPeriodFailure($value))->not->toBeNull();
})->with([
    fn () => ['2026-05'],
    fn () => 202605,
    fn () => null,
    fn () => true,
    fn () => 2026.05,
]);
