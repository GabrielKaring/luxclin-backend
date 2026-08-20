<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Services\Auth\PasswordResetService;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\Unauthenticated;

#[Group('Autenticação', 'Endpoints de autenticação via OAuth2 Proxy')]
#[Unauthenticated]
class ForgotPasswordController extends Controller
{
    public function __construct(
        private readonly PasswordResetService $passwordReset,
    ) {}

    #[Endpoint('Solicitar redefinição de senha', 'Envia o link de redefinição para a conta, quando ela existe e está fora do intervalo mínimo entre solicitações')]
    #[Response(['data' => ['message' => 'Se houver uma conta para este e-mail, o link de redefinição foi enviado.']], status: 200)]
    #[Response(['error' => true, 'code' => 'TOO_MANY_REQUESTS', 'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.'], status: 429)]
    public function __invoke(ForgotPasswordRequest $request): JsonResponse
    {
        $this->passwordReset->requestReset($request->validated('email'));

        return response()->json([
            'data' => ['message' => 'Se houver uma conta para este e-mail, o link de redefinição foi enviado.'],
        ]);
    }
}
