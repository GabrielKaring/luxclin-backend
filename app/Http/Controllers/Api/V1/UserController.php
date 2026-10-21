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

    #[Endpoint('Listar usuários', 'Lista a equipe da clínica (owner, admin, profissional e recepção, ativos e inativos), com paginação (15/pág) e busca opcional por nome ou e-mail. Clientes do portal não entram')]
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
        $this->authorize('create', [User::class, $request->input('role')]);

        $user = $this->userService->create(
            admin: $request->user(),
            name: $request->input('name'),
            email: $request->input('email'),
            role: $request->input('role'),
        );

        return response()->json(['data' => new UserResource($user)], 201);
    }

    #[Endpoint('Editar usuário', 'Atualiza nome, papel e/ou status (ativo/inativo) do usuário. Desativar manda para revisão os agendamentos pendentes ou confirmados do usuário que ainda vão começar: voltam para pendente com o motivo em review_reason. Tirar o papel de profissional de um usuário ativo faz o mesmo, com o mesmo motivo. Reativar não os devolve. O papel de um owner não pode ser alterado: enviar outro papel para um owner responde 403. Usuário de outra clínica ou cliente do portal responde 404')]
    #[Response(['data' => []], status: 200)]
    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        $this->authorize('update', [$user, $request->input('role')]);

        $updated = $this->userService->update(
            admin: $request->user(),
            user: $user,
            name: $request->input('name'),
            role: $request->input('role'),
            isActive: (bool) $request->input('is_active'),
        );

        return response()->json(['data' => new UserResource($updated)]);
    }
}
