<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;

describe('AppointmentStatus — valores persistidos', function (): void {
    it('values() devolve exatamente os estados aceitos pela coluna status', function (): void {
        expect(AppointmentStatus::values())->toBe([
            'pending',
            'confirmed',
            'in_progress',
            'completed',
            'cancelled',
            'no_show',
        ]);
    });

    it('valuesFreeingAgenda() devolve apenas os estados que liberam o horário', function (): void {
        expect(AppointmentStatus::valuesFreeingAgenda())->toBe(['cancelled', 'no_show']);
    });
});
