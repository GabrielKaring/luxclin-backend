<?php

declare(strict_types=1);

use App\Support\DayPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

describe('DayPeriod::on', function (): void {
    it('abre o dia na meia-noite local, expressa em UTC', function (): void {
        $day = DayPeriod::on('2026-07-10', 'America/Sao_Paulo');

        expect($day->start->timezoneName)->toBe('UTC')
            ->and($day->start->toDateTimeString())->toBe('2026-07-10 03:00:00');
    });

    it('fecha o dia na meia-noite local do dia seguinte, expressa em UTC', function (): void {
        $day = DayPeriod::on('2026-07-10', 'America/Sao_Paulo');

        expect($day->end()->timezoneName)->toBe('UTC')
            ->and($day->end()->toDateTimeString())->toBe('2026-07-11 03:00:00');
    });

    it('guarda a data pedida e o fuso recebido', function (): void {
        $day = DayPeriod::on('2026-07-10', 'America/Manaus');

        expect($day->value)->toBe('2026-07-10')
            ->and($day->timezone)->toBe('America/Manaus');
    });

    it('abre o dia antes da meia-noite UTC no fuso a leste de Greenwich', function (): void {
        $day = DayPeriod::on('2026-07-10', 'Pacific/Kiritimati');

        expect($day->value)->toBe('2026-07-10')
            ->and($day->start->toDateTimeString())->toBe('2026-07-09 10:00:00')
            ->and($day->end()->toDateTimeString())->toBe('2026-07-10 10:00:00');
    });

    it('encurta o dia em que o horário de verão começa em vez de somar 24 horas fixas', function (): void {
        $day = DayPeriod::on('2026-03-08', 'America/New_York');

        expect($day->start->toDateTimeString())->toBe('2026-03-08 05:00:00')
            ->and($day->end()->toDateTimeString())->toBe('2026-03-09 04:00:00');
    });
});

describe('DayPeriod::today', function (): void {
    it('assume o dia anterior no fuso a oeste que ainda não virou a meia-noite', function (): void {
        Carbon::setTestNow('2026-07-10 02:30:00');

        $day = DayPeriod::today('America/Sao_Paulo');

        expect($day->value)->toBe('2026-07-09')
            ->and($day->start->toDateTimeString())->toBe('2026-07-09 03:00:00')
            ->and($day->end()->toDateTimeString())->toBe('2026-07-10 03:00:00');
    });

    it('assume o dia seguinte no fuso a leste que já virou a meia-noite', function (): void {
        Carbon::setTestNow('2026-07-09 23:00:00');

        expect(DayPeriod::today('Pacific/Kiritimati')->value)->toBe('2026-07-10')
            ->and(DayPeriod::today('UTC')->value)->toBe('2026-07-09');
    });
});
