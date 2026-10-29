<?php

declare(strict_types=1);

use App\Services\Mail\ReminderBudget;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('libera o lembrete só abaixo dos limites de dia e de mês lidos da configuração', function (
    int $sentToday,
    int $sentEarlierThisMonth,
    array $limits,
    bool $allowed,
): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-15 15:00:00', 'UTC'));
    config($limits);

    DB::table('mail_daily_usage')->insert([
        ['day' => '2026-10-15', 'sent' => $sentToday],
        ['day' => '2026-10-01', 'sent' => $sentEarlierThisMonth],
    ]);

    expect(app(ReminderBudget::class)->allowsAnother())->toBe($allowed);
})->with([
    'dia abaixo do limite padrão de 60' => [59, 0, [], true],
    'dia no limite padrão de 60' => [60, 0, [], false],
    'mês abaixo do limite padrão de 2400' => [0, 2399, [], true],
    'mês no limite padrão de 2400' => [0, 2400, [], false],
    'limite diário elevado pela configuração' => [60, 0, ['mail.reminder_budget.daily_limit' => 61], true],
    'limite mensal elevado pela configuração' => [0, 2400, ['mail.reminder_budget.monthly_limit' => 2401], true],
]);
