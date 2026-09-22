<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\StoreClientAlertRequest;
use App\Http\Resources\ClientAlertResource;
use App\Models\User;
use App\Services\Client\ClientAlertService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Alertas do paciente', 'Alergias e ressalvas de conduta que a equipe precisa ver antes de atender')]
class ClientAlertController extends Controller
{
    public function __construct(
        private readonly ClientAlertService $alerts,
    ) {}

    #[Endpoint('Listar alertas', 'Alertas do paciente, com as contraindicações antes das ressalvas de conduta')]
    #[Response(['data' => []], status: 200)]
    public function index(Request $request, User $client): AnonymousResourceCollection
    {
        return ClientAlertResource::collection($this->alerts->list($request->user(), $client));
    }

    #[Endpoint('Registrar alerta', 'Adiciona uma alergia ou ressalva ao paciente')]
    #[Response(['data' => []], status: 201)]
    public function store(StoreClientAlertRequest $request, User $client): JsonResponse
    {
        $alert = $this->alerts->add($request->user(), $client, $request->validated());

        return response()->json(['data' => new ClientAlertResource($alert)], 201);
    }

    #[Endpoint('Corrigir alerta', 'Muda o tipo ou a descrição de um alerta do paciente')]
    #[Response(['data' => []], status: 200)]
    public function update(StoreClientAlertRequest $request, User $client, string $id): JsonResponse
    {
        $alert = $this->alerts->change($request->user(), $client, $id, $request->validated());

        return response()->json(['data' => new ClientAlertResource($alert)]);
    }

    #[Endpoint('Remover alerta', 'Tira o alerta da ficha do paciente')]
    #[Response([], status: 204)]
    public function destroy(Request $request, User $client, string $id): JsonResponse
    {
        $this->alerts->remove($request->user(), $client, $id);

        return response()->json(null, 204);
    }
}
