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

it('arredonda o dinheiro para os centavos mais próximos', function (): void {
    expect(CsvValue::money(1500.505)->value)->toBe('1500,51');
});

// ─── Percentual da comissão combinada ──────────────────────────────────────

it('formata o percentual inteiro sem casa decimal', function (): void {
    expect(CsvValue::percent(10)->value)->toBe('10%');
});

it('formata o percentual com meia casa decimal usando vírgula', function (): void {
    expect(CsvValue::percent(10.5)->value)->toBe('10,5%');
});

it('preserva as duas casas do percentual quebrado nos centésimos', function (): void {
    expect(CsvValue::percent(7.25)->value)->toBe('7,25%');
});

it('preenche dia e mês de um dígito com zero à esquerda', function (): void {
    expect(CsvValue::date(CarbonImmutable::parse('2026-01-05'))->value)->toBe('05/01/2026');
});

it('formata a data no fuso em que ela chega, sem convertê-la', function (): void {
    $date = CarbonImmutable::parse('2026-03-01 00:00:00', 'America/Sao_Paulo');

    expect(CsvValue::date($date)->value)->toBe('01/03/2026');
});
