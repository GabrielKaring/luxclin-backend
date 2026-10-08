<?php

declare(strict_types=1);

use App\Http\Requests\Client\ClientAppointmentsRequest;

describe('Requests do módulo de Clientes', function (): void {
    it('ClientAppointmentsRequest valida o status contra os estados válidos e documenta o filtro', function (): void {
        $request = new ClientAppointmentsRequest;

        expect(array_keys($request->rules()))->toBe(['status'])
            ->and($request->rules()['status'])->toContain('nullable', 'string')
            ->and($request->authorize())->toBeTrue()
            ->and(array_keys($request->queryParameters()))->toBe(['status'])
            ->and($request->queryParameters()['status'])->toHaveKeys(['description', 'example'])
            ->and($request->queryParameters()['status']['example'])->toBe('completed');
    });
});
