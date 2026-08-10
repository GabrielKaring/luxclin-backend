<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RefreshRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Services\Auth\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Autenticação', 'Endpoints de autenticação via OAuth2 Proxy')]
class AuthController extends Controller
{
    public function __construct(
        private readonly AuthService $authService,
    ) {}

    #[Endpoint('Login', 'Autentica o usuário e retorna tokens OAuth2')]
    #[Response(['access_token' => 'string', 'refresh_token' => 'string', 'token_type' => 'Bearer', 'expires_in' => 900], status: 200)]
    public function login(LoginRequest $request): JsonResponse
    {
        $tokens = $this->authService->login(
            email: $request->validated('email'),
            password: $request->validated('password'),
        );

        return response()->json(['data' => $tokens]);
    }

    #[Endpoint('Registro', 'Cria um novo usuário (sem vínculo de clínica)')]
    #[Response(['data' => ['access_token' => 'string', 'refresh_token' => 'string', 'token_type' => 'Bearer', 'expires_in' => 900]], status: 201)]
    public function register(RegisterRequest $request): JsonResponse
    {
        $tokens = $this->authService->register(
            name: $request->validated('name'),
            email: $request->validated('email'),
            password: $request->validated('password'),
        );

        return response()->json(['data' => $tokens], 201);
    }

    #[Endpoint('Refresh Token', 'Renova o access token usando o refresh token')]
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
