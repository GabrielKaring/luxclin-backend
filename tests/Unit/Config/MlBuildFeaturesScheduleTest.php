<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

function mlBuildFeaturesScheduledEvent(): Event
{
    $schedule = app(Schedule::class);

    foreach ($schedule->events() as $event) {
        if (str_contains($event->command ?? '', 'ml:build-features')) {
            return $event;
        }
    }

    throw new RuntimeException('ml:build-features não está agendado.');
}

it('agenda ml:build-features às 03:10, sem sobreposição, num único servidor e com callback de falha', function (): void {
    $event = mlBuildFeaturesScheduledEvent();

    expect($event->expression)->toBe('10 3 * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();

    $afterCallbacks = (new ReflectionProperty($event, 'afterCallbacks'))->getValue($event);

    expect($afterCallbacks)->not->toBeEmpty();
});
