<?php

declare(strict_types=1);

use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Requests\Auth\SetPasswordRequest;
use App\Http\Requests\Onboarding\SetOnboardingPasswordRequest;
use Illuminate\Support\Facades\Validator;
use Tests\Support\RequestDocumentation;

dataset('requests de senha', [
    'ChangePasswordRequest' => [ChangePasswordRequest::class],
    'ForgotPasswordRequest' => [ForgotPasswordRequest::class],
    'ResetPasswordRequest' => [ResetPasswordRequest::class],
    'SetPasswordRequest' => [SetPasswordRequest::class],
    'SetOnboardingPasswordRequest' => [SetOnboardingPasswordRequest::class],
]);

/*
 * O segundo valor lista as regras que nenhum exemplo estático satisfaz por
 * dependerem de estado fora do payload — sessão autenticada, no caso da senha
 * atual. Tudo o mais, política de senha inclusive, continua sendo cobrado.
 */
dataset('payloads de exemplo dos requests de senha', [
    'ChangePasswordRequest' => [ChangePasswordRequest::class, ['current_password:api']],
    'ForgotPasswordRequest' => [ForgotPasswordRequest::class, []],
    'ResetPasswordRequest' => [ResetPasswordRequest::class, []],
    'SetPasswordRequest' => [SetPasswordRequest::class, []],
    'SetOnboardingPasswordRequest' => [SetOnboardingPasswordRequest::class, []],
]);

describe('Documentação dos requests de senha', function (): void {
    it('publica exemplo que passa na própria validação do endpoint', function (string $requestClass, array $regrasDependentesDeEstado): void {
        $request = new $requestClass;

        $validator = Validator::make(
            RequestDocumentation::examplePayload($request),
            RequestDocumentation::rulesWithout($request, $regrasDependentesDeEstado),
        );

        expect($validator->errors()->all())->toBe([], sprintf(
            '%s: o payload de exemplo da documentação é recusado pelas próprias rules().',
            class_basename($requestClass),
        ));
    })->with('payloads de exemplo dos requests de senha');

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
    })->with('requests de senha');

    it('descreve e exemplifica cada parâmetro documentado', function (string $requestClass): void {
        $request = new $requestClass;

        foreach (RequestDocumentation::documentedParameters($request) as $source => $parameters) {
            foreach ($parameters as $parameter => $meta) {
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
    })->with('requests de senha');
});
