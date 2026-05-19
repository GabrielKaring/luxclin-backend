<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Portal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\PortalRegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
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

    #[Endpoint('Registro do cliente', 'Cria conta do paciente no portal, vinculando ao CPF existente ou criando novo cadastro')]
    #[Response(['data' => ['access_token' => 'string', 'refresh_token' => 'string']], status: 201)]
    public function register(PortalRegisterRequest $request): JsonResponse
    {
        $tokens = $this->portalAuthService->register($request->validated());

        $user = User::where('email', $request->validated('email'))->first();

        return response()->json([
            'data' => array_merge(['user' => new UserResource($user)], $tokens),
        ], 201);
    }
}
