<?php

declare(strict_types=1);

use App\Models\Appointment;
use App\Models\Clinic;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoAgendaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

const DEMO_AGENDA_TIMEZONE = 'America/Sao_Paulo';

const DEMO_AGENDA_FIXED_PER_RUN = 3 + 3 + 9;

function demoAgendaPastDaysInMonth(CarbonImmutable $today): int
{
    return collect(range(1, 12))
        ->filter(fn (int $back): bool => $today->subDays($back * 2)->month === $today->month)
        ->count();
}

it('semeia a agenda inteira de demonstração em qualquer horário, inclusive perto dos atendimentos fixos do dia, sem duplicar ao semear de novo', function (string $clock): void {
    $now = CarbonImmutable::parse($clock, DEMO_AGENDA_TIMEZONE);
    $this->travelTo($now);
    Clinic::factory()->create(['timezone' => DEMO_AGENDA_TIMEZONE]);

    $this->seed(DemoAgendaSeeder::class);
    $this->seed(DemoAgendaSeeder::class);

    expect(Appointment::query()->count())
        ->toBe(DEMO_AGENDA_FIXED_PER_RUN + demoAgendaPastDaysInMonth($now->startOfDay()));
})->with([
    '06:00' => '2026-10-20 06:00:00',
    '08:10' => '2026-10-20 08:10:00',
    '08:40' => '2026-10-20 08:40:00',
    '10:10' => '2026-10-20 10:10:00',
    '10:40' => '2026-10-20 10:40:00',
    '13:10' => '2026-10-20 13:10:00',
    '13:40' => '2026-10-20 13:40:00',
    '20:10' => '2026-10-20 20:10:00',
]);

it('semeia de novo mais tarde no mesmo dia sem colidir com os atendimentos da execução anterior', function (): void {
    Clinic::factory()->create(['timezone' => DEMO_AGENDA_TIMEZONE]);

    foreach (['08:10', '08:40', '10:10', '13:40'] as $time) {
        $this->travelTo(CarbonImmutable::parse("2026-10-20 {$time}:00", DEMO_AGENDA_TIMEZONE));
        $this->seed(DemoAgendaSeeder::class);
    }

    expect(Appointment::query()->count())->toBeGreaterThanOrEqual(DEMO_AGENDA_FIXED_PER_RUN + demoAgendaPastDaysInMonth(CarbonImmutable::parse('2026-10-20', DEMO_AGENDA_TIMEZONE)));
});
