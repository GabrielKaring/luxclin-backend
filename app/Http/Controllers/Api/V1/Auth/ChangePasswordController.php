<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Services\Auth\PasswordChangeService;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Autenticação', 'Endpoints de autenticação via OAuth2 Proxy')]
class ChangePasswordController extends Controller
{
    public function __construct(
        private readonly PasswordChangeService $passwordChange,
    ) {}

    #[Endpoint('Trocar a senha', 'Troca a senha da conta autenticada e encerra todas as sessões, inclusive a atual')]
    #[Response(['data' => ['message' => 'Senha alterada com sucesso. Entre novamente com a nova senha.']], status: 200)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['current_password' => ['A senha informada está incorreta.']]], status: 422)]
    #[Response(['error' => true, 'code' => 'TOO_MANY_REQUESTS', 'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.'], status: 429, description: 'Teto de 5 tentativas por minuto e 10 por hora por usuário. O cabeçalho Retry-After diz quantos segundos esperar.')]
    public function __invoke(ChangePasswordRequest $request): JsonResponse
    {
        $this->passwordChange->change(
            user: $request->user(),
            password: $request->validated('password'),
        );

        return response()->json([
            'data' => ['message' => 'Senha alterada com sucesso. Entre novamente com a nova senha.'],
        ]);
    }
}
