<?php

declare(strict_types=1);

use App\Models\PortalRegistrationIntent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

it('apaga as intenções de autocadastro do portal vencidas, de qualquer clínica, e mantém as que ainda estão no prazo', function (): void {
    Carbon::setTestNow('2026-10-09 12:00:00');
    PortalRegistrationIntent::factory()->create(['expires_at' => now()->subMinute()]);
    PortalRegistrationIntent::factory()->create(['expires_at' => now()->subDays(30)]);
    $noPrazo = PortalRegistrationIntent::factory()->create(['expires_at' => now()->addMinute()]);

    $this->artisan('portal:discard-expired-registrations')->assertSuccessful();

    expect(PortalRegistrationIntent::query()->pluck('id')->all())->toBe([$noPrazo->id]);
});

it('agenda o descarte das intenções de autocadastro do portal vencidas todo dia às 04:35', function (): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'portal:discard-expired-registrations'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('35 4 * * *');
});
