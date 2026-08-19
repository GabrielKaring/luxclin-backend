<?php

declare(strict_types=1);

use App\Http\Requests\Portal\PortalAvailabilityRequest;
use App\Http\Requests\Portal\PortalIndexAppointmentRequest;
use App\Http\Requests\Portal\PortalRegisterRequest;
use App\Http\Requests\Portal\PortalStoreAppointmentRequest;
use App\Http\Requests\Portal\PortalUpdateProfileRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/**
 * Parâmetros que a validação aceita, na forma como o consumidor os envia:
 * a chave-raiz de cada regra, mais o `<campo>_confirmation` que a regra
 * `confirmed` passa a exigir sem aparecer como chave própria em rules().
 *
 * @return list<string>
 */
function validatedParameterNames(FormRequest $request): array
{
    $names = [];

    foreach ($request->rules() as $field => $rules) {
        $root = Str::before((string) $field, '.');
        $names[] = $root;

        $ruleTokens = array_filter(is_array($rules) ? $rules : explode('|', (string) $rules), 'is_string');

        foreach ($ruleTokens as $token) {
            if (Str::before($token, ':') === 'confirmed') {
                $names[] = $root.'_confirmation';
            }
        }
    }

    return array_values(array_unique($names));
}

/**
 * Parâmetros que o Scribe publica na documentação do endpoint.
 *
 * @return list<string>
 */
function documentedParameterNames(FormRequest $request): array
{
    $documented = [];

    foreach (['queryParameters', 'bodyParameters'] as $source) {
        if (method_exists($request, $source)) {
            $documented = [...$documented, ...array_keys($request->{$source}())];
        }
    }

    return array_values(array_unique($documented));
}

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

        $validated = validatedParameterNames($request);
        $documented = documentedParameterNames($request);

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
