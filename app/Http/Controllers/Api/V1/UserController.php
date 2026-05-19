<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\CreateUserRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\User\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Usuários', 'Gestão de usuários da clínica (RBAC)')]
class UserController extends Controller
{
    public function __construct(
        private readonly UserService $userService,
    ) {}

    #[Endpoint('Listar usuários', 'Lista usuários da clínica com paginação (15/pág) e busca opcional')]
    #[Response(['data' => []], status: 200)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $users = $this->userService->list(
            admin: $request->user(),
            search: $request->query('search'),
        );

        return UserResource::collection($users);
    }

    #[Endpoint('Criar usuário', 'Cria usuário e envia e-mail de convite para definição de senha')]
    #[Response(['data' => []], status: 201)]
    public function store(CreateUserRequest $request): JsonResponse
    {
        try {
            $user = $this->userService->create(
                admin: $request->user(),
                name: $request->input('name'),
                email: $request->input('email'),
                role: $request->input('role'),
            );
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => new UserResource($user)], 201);
    }

    #[Endpoint('Editar usuário', 'Atualiza nome, papel e/ou status (ativo/inativo) do usuário')]
    #[Response(['data' => []], status: 200)]
    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        // Garante que o usuário pertence à mesma clínica
        if ($user->clinic_id !== $request->user()->clinic_id) {
            return response()->json(['message' => 'Não encontrado.'], 404);
        }

        // Admin não pode alterar a si próprio por esta rota
        if ($user->id === $request->user()->id) {
            return response()->json(['message' => 'Você não pode editar seu próprio usuário por esta rota.'], 403);
        }

        try {
            $updated = $this->userService->update(
                admin: $request->user(),
                user: $user,
                name: $request->input('name'),
                role: $request->input('role'),
                isActive: (bool) $request->input('is_active'),
            );
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => new UserResource($updated)]);
    }
}
