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

// ─── Percentual da comissão combinada ──────────────────────────────────────

it('formata o percentual inteiro sem casa decimal', function (): void {
    expect(CsvValue::percent(10)->value)->toBe('10%');
});

it('formata o percentual com meia casa decimal usando vírgula', function (): void {
    expect(CsvValue::percent(10.5)->value)->toBe('10,5%');
});

it('escreve o percentual zero sem casa decimal', function (): void {
    expect(CsvValue::percent(0)->value)->toBe('0%');
});

it('escreve o percentual cheio de cem por cento', function (): void {
    expect(CsvValue::percent(100)->value)->toBe('100%');
});

it('preserva as duas casas do percentual quebrado nos centésimos', function (): void {
    expect(CsvValue::percent(7.25)->value)->toBe('7,25%');
});

it('corta apenas o zero sobrando do percentual, preservando o décimo', function (): void {
    expect(CsvValue::percent(12.1)->value)->toBe('12,1%');
});

it('não deixa vírgula solta no fim do percentual inteiro', function (): void {
    expect(CsvValue::percent(20)->value)->not->toEndWith(',%');
});

it('emite o símbolo de porcentagem no fim do percentual', function (): void {
    expect(CsvValue::percent(15)->value)->toEndWith('%');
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

it('só pode ser construída pelas fábricas de valor', function (): void {
    expect((new ReflectionClass(CsvValue::class))->getConstructor()->isPrivate())->toBeTrue();
});
