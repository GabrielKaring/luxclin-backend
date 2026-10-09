<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterClinicRequest;
use App\Services\Clinic\ClinicRegistrationService;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\Unauthenticated;

#[Group('Autenticação', 'Endpoints de autenticação via OAuth2 Proxy')]
#[Unauthenticated]
class RegisterClinicController extends Controller
{
    public function __construct(
        private readonly ClinicRegistrationService $registration,
    ) {}

    #[Endpoint('Cadastrar clínica', 'Registra a intenção de cadastro com o aceite dos termos e envia o link de confirmação. A clínica só é criada quando o link é confirmado. Endereço que já tem conta recebe a mesma resposta e, no lugar do link, um e-mail orientando a entrar.')]
    #[Response(['data' => ['message' => 'Enviamos um e-mail para você confirmar o cadastro.']], status: 202)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['terms_accepted' => ['O campo aceite dos termos de uso deve ser aceito.']]], status: 422)]
    public function __invoke(RegisterClinicRequest $request): JsonResponse
    {
        $this->registration->register(
            $request->validated('clinic_name'),
            $request->validated('owner_name'),
            $request->validated('email'),
            (string) $request->ip(),
        );

        return response()->json([
            'data' => ['message' => 'Enviamos um e-mail para você confirmar o cadastro.'],
        ], 202);
    }
}
