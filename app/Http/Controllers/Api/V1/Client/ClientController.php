<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Client;

use App\Enums\AppointmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\ClientAppointmentsRequest;
use App\Http\Requests\Client\StoreClientRequest;
use App\Http\Requests\Client\UpdateClientRequest;
use App\Http\Resources\ClientAppointmentResource;
use App\Http\Resources\ClientResource;
use App\Http\Resources\ClientSummaryResource;
use App\Models\User;
use App\Services\Client\ClientService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Clientes', 'Cadastro e gestão de clientes/pacientes da clínica')]
class ClientController extends Controller
{
    public function __construct(
        private readonly ClientService $clientService,
    ) {}

    #[Endpoint('Listar clientes', 'Retorna clientes da clínica com paginação, busca (nome, CPF, telefone) e filtro por ativo')]
    #[Response(['data' => []], status: 200)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $active = match ($request->query('active')) {
            'true', '1' => true,
            'false', '0' => false,
            default => null,
        };

        $clients = $this->clientService->list(
            actor: $request->user(),
            search: $request->query('search'),
            active: $active,
        );

        return ClientResource::collection($clients);
    }

    #[Endpoint('Criar cliente', 'Cadastra novo cliente/paciente na clínica')]
    #[Response(['data' => []], status: 201)]
    public function store(StoreClientRequest $request): JsonResponse
    {
        $client = $this->clientService->create($request->user(), $request->validated());

        return response()->json(['data' => new ClientResource($client)], 201);
    }

    #[Endpoint('Detalhar cliente', 'Retorna os dados cadastrais de um cliente')]
    #[Response(['data' => []], status: 200)]
    public function show(Request $request, User $client): JsonResponse
    {
        $client = $this->clientService->find($request->user(), $client);

        return response()->json(['data' => new ClientResource($client)]);
    }

    #[Endpoint('Atualizar cliente', 'Atualiza os dados cadastrais do cliente')]
    #[Response(['data' => []], status: 200)]
    public function update(UpdateClientRequest $request, User $client): JsonResponse
    {
        $updated = $this->clientService->update($request->user(), $client, $request->validated());

        return response()->json(['data' => new ClientResource($updated)]);
    }

    #[Endpoint('Inativar cliente', 'Inativa o cliente (is_active=false); não há exclusão definitiva')]
    #[Response([], status: 204)]
    public function destroy(Request $request, User $client): JsonResponse
    {
        $this->clientService->deactivate($request->user(), $client);

        return response()->json(null, 204);
    }

    #[Endpoint('Histórico de agendamentos', 'Retorna os agendamentos do cliente com paginação e filtro opcional por status')]
    #[Response(['data' => []], status: 200)]
    public function appointments(ClientAppointmentsRequest $request, User $client): AnonymousResourceCollection
    {
        $appointments = $this->clientService->appointments(
            $request->user(),
            $client,
            $request->enum('status', AppointmentStatus::class),
        );

        return ClientAppointmentResource::collection($appointments);
    }

    #[Endpoint('Resumo do cliente', 'Retorna sessões concluídas, última visita, próximo agendamento e investimento total do cliente')]
    #[Response(['data' => []], status: 200)]
    public function summary(Request $request, User $client): JsonResponse
    {
        $summary = $this->clientService->summary($request->user(), $client);

        return response()->json(['data' => new ClientSummaryResource($summary)]);
    }
}
