<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Portal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\PortalRegisterRequest;
use App\Http\Resources\UserResource;
use App\Services\Auth\PortalAuthService;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Portal do Cliente', 'Endpoints do portal self-service do paciente')]
class PortalAuthController extends Controller
{
    public function __construct(
        private readonly PortalAuthService $portalAuthService,
    ) {}

    #[Endpoint('Registro do cliente', 'Cria conta do paciente no portal. Ficha da recepção sem e-mail e sem senha é vinculada ao CPF; havendo e-mail ou senha na ficha, o caminho é entrar ou recuperar a senha')]
    #[Response(['data' => ['access_token' => 'string', 'refresh_token' => 'string']], status: 201)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['cpf' => ['Não foi possível concluir o cadastro com estes dados. Se você já tem acesso ao portal, entre com sua senha ou use a recuperação de senha.']]], status: 422, description: 'CPF pertence a conta que já tem acesso ao portal.')]
    public function register(PortalRegisterRequest $request): JsonResponse
    {
        $result = $this->portalAuthService->register($request->validated());

        return response()->json([
            'data' => array_merge(['user' => new UserResource($result['user'])], $result['tokens']),
        ], 201);
    }
}
