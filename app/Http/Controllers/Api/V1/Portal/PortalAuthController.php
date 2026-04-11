<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Portal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\PortalRegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Auth\AuthService;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group("Portal do Cliente", "Endpoints do portal self-service do paciente")]
class PortalAuthController extends Controller
{
    public function __construct(
        private readonly AuthService $authService,
    ) {
    }

    #[Endpoint("Registro do cliente", "Cria conta do paciente no portal, vinculando ao CPF existente ou criando novo cadastro")]
    #[Response(['data' => ['access_token' => 'string', 'refresh_token' => 'string']], status: 201)]
    public function register(PortalRegisterRequest $request): JsonResponse
    {
        /** @var User|null $user */
        $user = User::where('cpf', $request->validated('cpf'))
            ->where('clinic_id', $request->validated('clinic_id'))
            ->first();

        if ($user) {
            $user->update([
                'email'    => $request->validated('email'),
                'password' => $request->validated('password'),
                'phone'    => $request->validated('phone'),
            ]);
        } else {
            $user = User::create([
                'name'      => $request->validated('name'),
                'email'     => $request->validated('email'),
                'password'  => $request->validated('password'),
                'cpf'       => $request->validated('cpf'),
                'phone'     => $request->validated('phone'),
                'clinic_id' => $request->validated('clinic_id'),
            ]);
        }

        if (! $user->hasRole('client')) {
            $user->assignRole('client');
        }

        $tokens = $this->authService->login(
            email: $request->validated('email'),
            password: $request->validated('password'),
        );

        return response()->json([
            'data' => array_merge(['user' => new UserResource($user)], $tokens),
        ], 201);
    }
}
