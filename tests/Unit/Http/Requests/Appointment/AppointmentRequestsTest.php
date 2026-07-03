<?php

declare(strict_types=1);

use App\Http\Requests\Appointment\AvailabilityRequest;
use App\Http\Requests\Appointment\CancelAppointmentRequest;
use App\Http\Requests\Appointment\IndexAppointmentRequest;
use App\Http\Requests\Appointment\StoreAppointmentRequest;

describe('Requests do módulo de Agendamentos', function (): void {
    it('StoreAppointmentRequest expõe regras e documentação de todos os campos', function (): void {
        $request = new StoreAppointmentRequest;

        expect(array_keys($request->rules()))->toBe([
            'client_id', 'professional_id', 'procedure_id', 'room_id', 'starts_at', 'notes',
        ])->and(array_keys($request->bodyParameters()))->toBe([
            'client_id', 'professional_id', 'procedure_id', 'room_id', 'starts_at', 'notes',
        ]);

        foreach ($request->bodyParameters() as $meta) {
            expect($meta)->toHaveKeys(['description', 'example']);
        }
    });

    it('IndexAppointmentRequest expõe regras e documentação da agenda', function (): void {
        $request = new IndexAppointmentRequest;

        expect(array_keys($request->rules()))->toBe(['date', 'to', 'professional_id'])
            ->and(array_keys($request->queryParameters()))->toBe(['date', 'to', 'professional_id']);

        foreach ($request->queryParameters() as $meta) {
            expect($meta)->toHaveKeys(['description', 'example']);
        }
    });

    it('AvailabilityRequest expõe regras e documentação da disponibilidade', function (): void {
        $request = new AvailabilityRequest;

        expect(array_keys($request->rules()))->toBe(['professional_id', 'procedure_id', 'date'])
            ->and(array_keys($request->queryParameters()))->toBe(['professional_id', 'procedure_id', 'date']);

        foreach ($request->queryParameters() as $meta) {
            expect($meta)->toHaveKeys(['description', 'example']);
        }
    });

    it('CancelAppointmentRequest exige motivo e documenta o campo', function (): void {
        $request = new CancelAppointmentRequest;

        expect($request->rules())->toHaveKey('reason')
            ->and($request->rules()['reason'])->toContain('required')
            ->and($request->bodyParameters())->toHaveKey('reason')
            ->and($request->bodyParameters()['reason'])->toHaveKeys(['description', 'example']);
    });
});
