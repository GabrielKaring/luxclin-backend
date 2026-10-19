<?php

declare(strict_types=1);

use App\Models\ClinicRegistrationIntent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

it('apaga as intenções de cadastro vencidas e mantém as que ainda estão no prazo', function (): void {
    Carbon::setTestNow('2026-10-09 12:00:00');
    ClinicRegistrationIntent::factory()->create(['expires_at' => now()->subMinute()]);
    ClinicRegistrationIntent::factory()->create(['expires_at' => now()->subDays(30)]);
    $noPrazo = ClinicRegistrationIntent::factory()->create(['expires_at' => now()->addMinute()]);

    $this->artisan('clinic:discard-expired-registrations')->assertSuccessful();

    expect(ClinicRegistrationIntent::query()->pluck('id')->all())->toBe([$noPrazo->id]);
});

it('agenda o descarte das intenções de cadastro vencidas uma vez por dia', function (): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'clinic:discard-expired-registrations'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toMatch('/^\d+ \d+ \* \* \*$/');
});
