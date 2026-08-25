<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Portal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\PortalUpdateProfileRequest;
use App\Http\Resources\PortalProfileResource;
use App\Services\User\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Portal do Cliente', 'Endpoints do portal self-service do paciente')]
class PortalProfileController extends Controller
{
    public function __construct(
        private readonly UserService $users,
    ) {}

    #[Endpoint('Ler meu cadastro', 'Devolve o cadastro do próprio cliente para preencher a tela de perfil. O alvo é sempre o usuário autenticado — não há id na entrada, então não existe caminho para ler o cadastro de outra pessoa.')]
    #[Response(['data' => ['id' => 'uuid', 'name' => 'Carla Nunes', 'email' => 'carla@exemplo.com', 'phone' => '(11) 98888-7777']], status: 200)]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'], status: 403)]
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => new PortalProfileResource($request->user())]);
    }

    #[Endpoint('Atualizar meu cadastro', 'Atualiza os dados de contato do próprio cliente. O alvo é sempre o usuário autenticado — não há id na entrada. E-mail e senha não passam por aqui: dependem, respectivamente, da confirmação do endereço novo e da prova de posse da senha atual.')]
    #[Response(['data' => ['id' => 'uuid', 'name' => 'Carla Nunes', 'email' => 'carla@exemplo.com', 'phone' => '(11) 98888-7777']], status: 200)]
    public function update(PortalUpdateProfileRequest $request): JsonResponse
    {
        $user = $this->users->updateOwnProfile($request->user(), $request->validated());

        return response()->json(['data' => new PortalProfileResource($user)]);
    }
}
