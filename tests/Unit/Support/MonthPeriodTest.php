<?php

declare(strict_types=1);

use App\Support\MonthPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/*
|--------------------------------------------------------------------------
| MonthPeriod — a competência mensal no fuso de quem opera a clínica
|--------------------------------------------------------------------------
|
| `start` é o instante UTC da meia-noite local do dia 1º e `end()` é o primeiro
| instante do mês seguinte, também local: a janela é [start, end). `days()`
| devolve o eixo completo do mês em datas locais. Nada disso pode ser feito
| somando mês em UTC — em fuso com horário de verão o offset muda no meio do
| mês e a janela erra uma hora.
|
*/

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

it('abre o mês na meia-noite local, expressa em UTC', function (): void {
    $month = MonthPeriod::fromValue('2026-05', 'America/Sao_Paulo');

    expect($month->start->timezoneName)->toBe('UTC')
        ->and($month->start->toDateTimeString())->toBe('2026-05-01 03:00:00');
});

it('fecha o mês na meia-noite local do dia 1º do mês seguinte, expressa em UTC', function (): void {
    $month = MonthPeriod::fromValue('2026-05', 'America/Sao_Paulo');

    expect($month->end()->toDateTimeString())->toBe('2026-06-01 03:00:00');
});

it('guarda o fuso recebido junto do período', function (): void {
    $month = MonthPeriod::fromValue('2026-05', 'America/Manaus');

    expect($month->timezone)->toBe('America/Manaus')
        ->and($month->value)->toBe('2026-05')
        ->and($month->start->toDateTimeString())->toBe('2026-05-01 04:00:00');
});

it('abre o mês na própria meia-noite quando o fuso é UTC', function (): void {
    $month = MonthPeriod::fromValue('2026-05', 'UTC');

    expect($month->start->toDateTimeString())->toBe('2026-05-01 00:00:00')
        ->and($month->end()->toDateTimeString())->toBe('2026-06-01 00:00:00');
});

it('abre o mês antes da meia-noite UTC no fuso a leste de Greenwich', function (): void {
    $month = MonthPeriod::fromValue('2026-05', 'Asia/Tokyo');

    expect($month->start->toDateTimeString())->toBe('2026-04-30 15:00:00')
        ->and($month->end()->toDateTimeString())->toBe('2026-05-31 15:00:00');
});

// ─── Meses de tamanho irregular ─────────────────────────────────────────────

it('fecha o mês curto no dia 1º do mês seguinte', function (): void {
    $month = MonthPeriod::fromValue('2026-02', 'America/Sao_Paulo');

    expect($month->end()->toDateTimeString())->toBe('2026-03-01 03:00:00');
});

it('atravessa a virada do ano', function (): void {
    $month = MonthPeriod::fromValue('2026-12', 'America/Sao_Paulo');

    expect($month->end()->toDateTimeString())->toBe('2027-01-01 03:00:00');
});

it('devolve um dia para cada dia do mês', function (string $period, int $dias, string $ultimo): void {
    $days = MonthPeriod::fromValue($period, 'America/Sao_Paulo')->days();

    expect($days)->toHaveCount($dias)
        ->and($days[0])->toBe($period.'-01')
        ->and(end($days))->toBe($ultimo);
})->with([
    'mês de 31 dias' => ['2026-01', 31, '2026-01-31'],
    'mês de 30 dias' => ['2026-04', 30, '2026-04-30'],
    'fevereiro comum' => ['2026-02', 28, '2026-02-28'],
    'fevereiro bissexto' => ['2028-02', 29, '2028-02-29'],
]);

// ─── Fuso com horário de verão ──────────────────────────────────────────────

it('fecha o mês em que o horário de verão começa sem escorregar uma hora', function (): void {
    // Lisboa entra em WEST (UTC+1) em 29/03/2026: março abre com offset zero e
    // termina com offset um.
    $month = MonthPeriod::fromValue('2026-03', 'Europe/Lisbon');

    expect($month->start->toDateTimeString())->toBe('2026-03-01 00:00:00')
        ->and($month->end()->toDateTimeString())->toBe('2026-03-31 23:00:00');
});

it('fecha o mês em que o horário de verão termina sem escorregar uma hora', function (): void {
    // Lisboa volta a WET (UTC+0) em 25/10/2026: outubro abre com offset um e
    // termina com offset zero.
    $month = MonthPeriod::fromValue('2026-10', 'Europe/Lisbon');

    expect($month->start->toDateTimeString())->toBe('2026-09-30 23:00:00')
        ->and($month->end()->toDateTimeString())->toBe('2026-11-01 00:00:00');
});

it('fecha o mês da entrada do horário de verão americano sem escorregar uma hora', function (): void {
    // Nova York entra em EDT (UTC-4) em 08/03/2026, vinda de EST (UTC-5).
    $month = MonthPeriod::fromValue('2026-03', 'America/New_York');

    expect($month->start->toDateTimeString())->toBe('2026-03-01 05:00:00')
        ->and($month->end()->toDateTimeString())->toBe('2026-04-01 04:00:00');
});

it('lista os dias do mês da virada do horário de verão sem repetir nem pular data', function (string $timezone): void {
    $days = MonthPeriod::fromValue('2026-03', $timezone)->days();

    $esperados = array_map(
        fn (int $dia): string => sprintf('2026-03-%02d', $dia),
        range(1, 31),
    );

    expect($days)->toBe($esperados);
})->with(['Europe/Lisbon', 'America/New_York']);

it('lista os dias do mês da saída do horário de verão sem repetir nem pular data', function (): void {
    $days = MonthPeriod::fromValue('2026-10', 'Europe/Lisbon')->days();

    expect($days)->toHaveCount(31)
        ->and(array_unique($days))->toHaveCount(31)
        ->and($days[0])->toBe('2026-10-01')
        ->and(end($days))->toBe('2026-10-31');
});

it('cobre a janela do mês inteiro no fuso com horário de verão', function (): void {
    $month = MonthPeriod::fromValue('2026-03', 'America/New_York');

    // 31 dias menos a hora que a entrada do horário de verão apaga.
    expect((int) $month->start->diffInHours($month->end()))->toBe(31 * 24 - 1);
});

// ─── Período ausente: mês corrente do relógio da clínica ────────────────────

it('assume o mês corrente do fuso informado quando o período é nulo', function (): void {
    Carbon::setTestNow('2026-05-15 10:00:00');

    expect(MonthPeriod::fromValue(null, 'America/Sao_Paulo')->value)->toBe('2026-05');
});

it('assume o mês do relógio local, e não o do relógio UTC, na virada do mês', function (): void {
    // 2026-06-01 01:00 UTC ainda é 31 de maio em São Paulo.
    Carbon::setTestNow('2026-06-01 01:00:00');

    expect(MonthPeriod::fromValue(null, 'America/Sao_Paulo')->value)->toBe('2026-05')
        ->and(MonthPeriod::fromValue(null, 'UTC')->value)->toBe('2026-06');
});

it('assume o mês seguinte no fuso a leste que já virou o mês', function (): void {
    // 2026-05-31 23:00 UTC já é 1º de junho em Tóquio.
    Carbon::setTestNow('2026-05-31 23:00:00');

    expect(MonthPeriod::fromValue(null, 'Asia/Tokyo')->value)->toBe('2026-06')
        ->and(MonthPeriod::fromValue(null, 'UTC')->value)->toBe('2026-05');
});

it('não avança de mês no último instante local do mês', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-01-31 23:59:59', 'America/Sao_Paulo'));

    expect(MonthPeriod::fromValue(null, 'America/Sao_Paulo')->value)->toBe('2026-01');
});

it('não herda o dia de hoje ao montar o começo do mês', function (): void {
    Carbon::setTestNow('2026-05-31 12:00:00');

    expect(MonthPeriod::fromValue('2026-02', 'America/Sao_Paulo')->start->toDateTimeString())
        ->toBe('2026-02-01 03:00:00');
});
