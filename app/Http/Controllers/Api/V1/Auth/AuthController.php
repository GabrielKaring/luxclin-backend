<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RefreshRequest;
use App\Services\Auth\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\Unauthenticated;

#[Group('Autenticação', 'Endpoints de autenticação via OAuth2 Proxy')]
class AuthController extends Controller
{
    public function __construct(
        private readonly AuthService $authService,
    ) {}

    #[Endpoint('Login', 'Autentica o usuário e retorna tokens OAuth2')]
    #[Unauthenticated]
    #[Response(['data' => ['access_token' => 'string', 'refresh_token' => 'string', 'token_type' => 'Bearer', 'expires_in' => 3600, 'refresh_token_expires_in' => 604800]], status: 200)]
    #[Response(['error' => true, 'code' => 'INVALID_CREDENTIALS', 'message' => 'As credenciais fornecidas estão incorretas.'], status: 401, description: 'Resposta idêntica para e-mail inexistente e senha errada, e sem indicar quantas tentativas restam.')]
    #[Response(['error' => true, 'code' => 'ACCOUNT_LOCKED', 'message' => 'A conta foi travada por tentativas de acesso em série. Verifique seu e-mail para definir uma nova senha.'], status: 401, description: 'A conta só volta a autenticar definindo nova senha pelo link enviado ao dono.')]
    #[Response(['error' => true, 'code' => 'TOO_MANY_REQUESTS', 'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.'], status: 429, description: 'Acompanha o header Retry-After, em segundos. Ocorre também para e-mail inexistente, para que a recusa não revele se a conta existe.')]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['email' => ['O e-mail é obrigatório.'], 'password' => ['A senha é obrigatória.']]], status: 422)]
    public function login(LoginRequest $request): JsonResponse
    {
        $tokens = $this->authService->login(
            email: $request->validated('email'),
            password: $request->validated('password'),
        );

        return response()->json(['data' => $tokens]);
    }

    #[Endpoint('Refresh Token', 'Renova o access token usando o refresh token')]
    #[Unauthenticated]
    public function refresh(RefreshRequest $request): JsonResponse
    {
        $tokens = $this->authService->refresh($request->validated('refresh_token'));

        return response()->json(['data' => $tokens]);
    }

    #[Endpoint('Logout', 'Encerra a sessão atual, revogando o access token e o refresh token')]
    #[Response(['data' => ['message' => 'Sessão encerrada com sucesso.']], status: 200)]
    public function logout(Request $request): JsonResponse
    {
        $this->authService->logout($request->user()->token());

        return response()->json([
            'data' => ['message' => 'Sessão encerrada com sucesso.'],
        ]);
    }
}
