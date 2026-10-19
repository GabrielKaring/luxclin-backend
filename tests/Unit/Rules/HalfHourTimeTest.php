<?php

declare(strict_types=1);

use App\Rules\HalfHourTime;

function halfHourFailure(mixed $value): ?string
{
    $message = null;

    (new HalfHourTime)->validate('opening_time', $value, function (string $error) use (&$message): void {
        $message = $error;
    });

    return $message;
}

it('aceita horários na grade de 30 minutos', function (string $value): void {
    expect(halfHourFailure($value))->toBeNull();
})->with(['00:00', '23:30']);

it('rejeita minutos fora da grade de 30 minutos', function (string $value): void {
    expect(halfHourFailure($value))->toBe('O horário deve estar em intervalos de 30 minutos (ex.: 08:00 ou 08:30).');
})->with(['08:15']);

it('rejeita horas inexistentes mesmo com o minuto na grade', function (string $value): void {
    expect(halfHourFailure($value))->not->toBeNull();
})->with(['24:00']);

it('rejeita formatos que não são H:i', function (mixed $value): void {
    expect(halfHourFailure($value))->not->toBeNull();
})->with(['8:00', '08:00:00', 830]);
