<?php

declare(strict_types=1);

use App\Support\CsvValue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

it('formata dinheiro com vírgula decimal e duas casas', function (): void {
    expect(CsvValue::money(150.5)->value)->toBe('150,50');
});

it('formata dinheiro sem separador de milhar', function (): void {
    expect(CsvValue::money(1234567.89)->value)->toBe('1234567,89');
});

it('preserva o sinal do dinheiro negativo', function (): void {
    expect(CsvValue::money(-1500.5)->value)->toBe('-1500,50');
});

it('arredonda o dinheiro para os centavos mais próximos', function (): void {
    expect(CsvValue::money(1500.505)->value)->toBe('1500,51');
});

it('arredonda o dinheiro negativo afastando-se do zero', function (): void {
    expect(CsvValue::money(-1500.505)->value)->toBe('-1500,51');
});

it('escreve o zero com as duas casas decimais', function (): void {
    expect(CsvValue::money(0.0)->value)->toBe('0,00');
});

it('não emite símbolo de moeda junto do dinheiro', function (): void {
    expect(CsvValue::money(150.0)->value)->not->toContain('R$');
});

it('formata data em dd/mm/aaaa', function (): void {
    expect(CsvValue::date(CarbonImmutable::parse('2026-05-14'))->value)->toBe('14/05/2026');
});

it('preenche dia e mês de um dígito com zero à esquerda', function (): void {
    expect(CsvValue::date(CarbonImmutable::parse('2026-01-05'))->value)->toBe('05/01/2026');
});

it('formata a data no fuso em que ela chega, sem convertê-la', function (): void {
    $date = CarbonImmutable::parse('2026-03-01 00:00:00', 'America/Sao_Paulo');

    expect(CsvValue::date($date)->value)->toBe('01/03/2026');
});

it('aceita tanto Carbon mutável quanto imutável como data', function (): void {
    expect(CsvValue::date(Carbon::parse('2026-12-31'))->value)->toBe('31/12/2026');
});

it('só pode ser construída pelas fábricas de dinheiro e data', function (): void {
    expect((new ReflectionClass(CsvValue::class))->getConstructor()->isPrivate())->toBeTrue();
});
