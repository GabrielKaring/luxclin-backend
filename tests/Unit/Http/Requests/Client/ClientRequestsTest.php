<?php

declare(strict_types=1);

use App\Http\Requests\Client\ClientAppointmentsRequest;
use App\Models\Appointment;

describe('Requests do módulo de Clientes', function (): void {
    it('ClientAppointmentsRequest valida o status contra os estados válidos', function (): void {
        $request = new ClientAppointmentsRequest;

        expect(array_keys($request->rules()))->toBe(['status'])
            ->and($request->rules()['status'])->toContain('nullable', 'string')
            ->and($request->authorize())->toBeTrue();
    });

    it('ClientAppointmentsRequest documenta o filtro de status', function (): void {
        $request = new ClientAppointmentsRequest;

        expect(array_keys($request->queryParameters()))->toBe(['status'])
            ->and($request->queryParameters()['status'])->toHaveKeys(['description', 'example'])
            ->and($request->queryParameters()['status']['example'])->toBe(Appointment::STATUS_COMPLETED);
    });
});
