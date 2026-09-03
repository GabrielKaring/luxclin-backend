<?php

declare(strict_types=1);

use App\Http\Requests\Portal\PortalAvailabilityRequest;
use App\Http\Requests\Portal\PortalIndexAppointmentRequest;
use App\Http\Requests\Portal\PortalRegisterRequest;
use App\Http\Requests\Portal\PortalStoreAppointmentRequest;
use App\Http\Requests\Portal\PortalUpdateProfileRequest;
use Tests\Support\RequestDocumentation;

dataset('requests do portal', [
    'PortalAvailabilityRequest' => [PortalAvailabilityRequest::class],
    'PortalIndexAppointmentRequest' => [PortalIndexAppointmentRequest::class],
    'PortalRegisterRequest' => [PortalRegisterRequest::class],
    'PortalStoreAppointmentRequest' => [PortalStoreAppointmentRequest::class],
    'PortalUpdateProfileRequest' => [PortalUpdateProfileRequest::class],
]);

describe('Documentação dos requests do portal', function (): void {
    it('documenta exatamente os parâmetros que a validação aceita', function (string $requestClass): void {
        $request = new $requestClass;

        $validated = RequestDocumentation::validatedParameterNames($request);
        $documented = RequestDocumentation::documentedParameterNames($request);

        sort($validated);
        sort($documented);

        $naoDocumentados = array_values(array_diff($validated, $documented));
        $inexistentes = array_values(array_diff($documented, $validated));

        expect($documented)->toBe($validated, sprintf(
            '%s: aceitos mas não documentados [%s]; documentados mas não aceitos [%s].',
            class_basename($requestClass),
            implode(', ', $naoDocumentados) ?: '-',
            implode(', ', $inexistentes) ?: '-',
        ));
    })->with('requests do portal');

    it('descreve e exemplifica cada parâmetro documentado', function (string $requestClass): void {
        $request = new $requestClass;

        foreach (['queryParameters', 'bodyParameters'] as $source) {
            if (! method_exists($request, $source)) {
                continue;
            }

            foreach ($request->{$source}() as $parameter => $meta) {
                expect($meta)->toHaveKeys(['description', 'example'], sprintf(
                    '%s::%s(): o parâmetro "%s" está sem descrição ou exemplo.',
                    class_basename($requestClass),
                    $source,
                    $parameter,
                ));

                expect(trim((string) $meta['description']))->not->toBe('', sprintf(
                    '%s::%s(): a descrição de "%s" está vazia.',
                    class_basename($requestClass),
                    $source,
                    $parameter,
                ));
            }
        }
    })->with('requests do portal');
});
