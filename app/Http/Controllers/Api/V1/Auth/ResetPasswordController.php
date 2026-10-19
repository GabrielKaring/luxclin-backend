<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Services\Auth\PasswordResetService;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\Unauthenticated;

#[Group('Autenticação', 'Endpoints de autenticação via OAuth2 Proxy')]
#[Unauthenticated]
class ResetPasswordController extends Controller
{
    public function __construct(
        private readonly PasswordResetService $passwordReset,
    ) {}

    #[Endpoint('Concluir redefinição de senha', 'Grava a nova senha a partir do token do e-mail e encerra as sessões ativas da conta')]
    #[Response(['data' => ['message' => 'Senha redefinida com sucesso.']], status: 200)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['token' => ['Link inválido ou expirado. Solicite uma nova redefinição de senha.']]], status: 422)]
    public function __invoke(ResetPasswordRequest $request): JsonResponse
    {
        $this->passwordReset->resetPassword(
            token: $request->validated('token'),
            password: $request->validated('password'),
        );

        return response()->json([
            'data' => ['message' => 'Senha redefinida com sucesso.'],
        ]);
    }
}
