<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Client;

use App\Enums\AppointmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\ClientAppointmentsRequest;
use App\Http\Requests\Client\IndexClientRequest;
use App\Http\Requests\Client\StoreClientRequest;
use App\Http\Requests\Client\UpdateClientRequest;
use App\Http\Resources\ClientAppointmentResource;
use App\Http\Resources\ClientListItemResource;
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
use Knuckles\Scribe\Attributes\ResponseField;

#[Group('Clientes', 'Cadastro e gestão de clientes/pacientes da clínica')]
class ClientController extends Controller
{
    private const EXAMPLE_LAST_VISIT = '2026-09-18T14:00:00.000000Z';

    private const ACCESS_DENIED = 'Acesso negado.';

    public function __construct(
        private readonly ClientService $clientService,
    ) {}

    #[Endpoint('Listar clientes', 'Retorna clientes da clínica com paginação, busca (nome, CPF, telefone) e filtro por ativo. A busca é parcial no nome e no telefone; no CPF, é parcial para quem tem patients.view-identity e, para os demais, que veem o CPF parcial, só casa com os 11 dígitos exatos. Quem tem patients.view ou medical-records.full-access recebe a clínica inteira; quem tem medical-records.view sem nenhuma das duas, como o profissional por padrão, recebe apenas os pacientes que já atendeu, com agendamento em andamento ou concluído, com os mesmos filtros e a mesma forma de item. Cada item traz os dados cadastrais e mais três campos: completed_sessions e last_visit contam só os atendimentos concluídos (a quantidade e o início do mais recente; cancelado e excluído não contam). is_new é true quando o primeiro atendimento concluído começou nos últimos 30 dias, ou, sem nenhum concluído, quando o cadastro é dos últimos 30 dias; a janela conta dias corridos no fuso da clínica, com o 30º dia antes de hoje incluído. Datas em ISO 8601 UTC. O detalhe do cliente não traz esses campos')]
    #[Response(['data' => [[
        'id' => '01a0d8d9-f71d-700c-a452-b58c820d3a2c',
        'full_name' => 'Bia Tamoio',
        'cpf' => '***.456.789-**',
        'phone' => '(11) 98765-4321',
        'email' => 'bia@example.com',
        'birth_date' => null,
        'age' => 34,
        'gender' => 'female',
        'notes' => null,
        'guardian_name' => null,
        'guardian_cpf' => null,
        'is_active' => true,
        'is_vip' => false,
        'created_at' => '2025-03-01T12:00:00.000000Z',
        'updated_at' => self::EXAMPLE_LAST_VISIT,
        'completed_sessions' => 12,
        'last_visit' => self::EXAMPLE_LAST_VISIT,
        'is_new' => false,
    ]]], status: 200)]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => self::ACCESS_DENIED], status: 403, description: 'sem patients.view nem medical-records.view; medical-records.full-access sozinho não abre a rota')]
    #[ResponseField('data.completed_sessions', 'integer', 'Quantidade de atendimentos concluídos')]
    #[ResponseField('data.last_visit', 'string', 'Início do concluído mais recente; null sem concluídos', nullable: true)]
    #[ResponseField('data.is_new', 'boolean', 'Primeiro concluído nos últimos 30 dias ou, sem concluídos, cadastro nos últimos 30 dias, no fuso da clínica')]
    public function index(IndexClientRequest $request): AnonymousResourceCollection
    {
        $clients = $this->clientService->list(
            actor: $request->user(),
            perPage: $request->perPage(),
            search: $request->query('search'),
            active: $request->activeFilter(),
        );

        return ClientListItemResource::collection($clients);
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

    #[Endpoint('Inativar cliente', 'Inativa o cliente (is_active=false) e encerra todas as sessões dele no portal: o access token e o refresh token já emitidos deixam de valer. Não há exclusão definitiva')]
    #[Response([], status: 204)]
    public function destroy(Request $request, User $client): JsonResponse
    {
        $this->clientService->deactivate($request->user(), $client);

        return response()->json(null, 204);
    }

    #[Endpoint('Excluir paciente', 'Exclusão lógica do paciente já inativado, sem agendamento pendente ou confirmado pela frente e sem solicitação LGPD pendente: ele sai de Clientes, da agenda e dos seletores, não entra mais no portal (o login responde INVALID_CREDENTIALS) e tem as sessões e os links pendentes revogados. Agendamentos, prontuário e comissões continuam com o nome dele. O e-mail continua ocupado: recadastrar com ele responde 422. O CPF fica livre para uma ficha nova na clínica, que nasce sem o histórico da excluída. Paciente de outra clínica, inexistente ou que não é cliente responde 404')]
    #[Response([], status: 204)]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => self::ACCESS_DENIED], status: 403, description: 'sem patients.delete')]
    #[Response(['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.'], status: 404, description: 'paciente de outra clínica, inexistente ou alvo que não é cliente')]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'Inative o paciente antes de excluí-lo.', 'suggestions' => []], status: 409, description: 'o paciente está ativo')]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'O paciente tem agendamento futuro; cancele antes de excluir.', 'suggestions' => []], status: 409, description: 'há agendamento pendente ou confirmado que ainda vai começar')]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'O paciente tem solicitação LGPD pendente; atenda antes de excluir.', 'suggestions' => []], status: 409, description: 'há solicitação LGPD pendente, de qualquer tipo')]
    public function destroyAccount(Request $request, User $client): JsonResponse
    {
        $this->clientService->deleteAccount($request->user(), $client);

        return response()->json(null, 204);
    }

    #[Endpoint('Histórico de agendamentos', 'Retorna os agendamentos do cliente com paginação e filtro opcional por status. price (string decimal) sai null, com a chave presente, para quem não tem financial.view-reports, appointments.view-all nem patients.view-own-portal, como o professional pelos padrões do papel')]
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

    #[Endpoint('Resumo do cliente', 'Indicadores do paciente para o cabeçalho da ficha. completed_sessions, first_visit, last_visit e total_investment contam só os atendimentos concluídos: a quantidade, o início do mais antigo, o início do mais recente e a soma dos preços. first_visit é o "paciente desde": a data do primeiro atendimento concluído, não a do cadastro. total_investment é number, e valor sem centavos pode chegar inteiro (720); sai null, com a chave presente, para quem não tem financial.view-reports, appointments.view-all nem patients.view-own-portal, como o professional. next_appointment é o início do atendimento pendente ou confirmado mais próximo que começa depois de agora; cancelado, falta, em andamento e concluído ficam fora. Atendimento excluído não conta. Paciente sem atendimento devolve 0, null, null, null e 0 (ou null em total_investment, pela regra do preço). Datas em ISO 8601 UTC. Quem não tem patients.view nem medical-records.full-access só lê o paciente que atendeu; os demais recebem 404, como paciente de outra clínica')]
    #[Response(['data' => [
        'completed_sessions' => 12,
        'first_visit' => '2025-03-11T12:00:00.000000Z',
        'last_visit' => self::EXAMPLE_LAST_VISIT,
        'next_appointment' => '2026-10-02T13:30:00.000000Z',
        'total_investment' => 4820.5,
    ]], status: 200, description: 'Paciente com atendimentos')]
    #[ResponseField('data.completed_sessions', 'integer', 'Quantidade de atendimentos concluídos')]
    #[ResponseField('data.first_visit', 'string', 'Início do concluído mais antigo (paciente desde); null sem concluídos', nullable: true)]
    #[ResponseField('data.last_visit', 'string', 'Início do concluído mais recente; null sem concluídos', nullable: true)]
    #[ResponseField('data.next_appointment', 'string', 'Início do pendente ou confirmado mais próximo depois de agora; null sem nenhum', nullable: true)]
    #[ResponseField('data.total_investment', 'number', 'Soma dos preços dos concluídos; sem centavos pode chegar inteiro. null para quem não tem financial.view-reports, appointments.view-all nem patients.view-own-portal', nullable: true)]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => self::ACCESS_DENIED], status: 403, description: 'Papel sem patients.view nem medical-records.view, como o client.')]
    #[Response(['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.'], status: 404, description: 'Paciente de outra clínica, alvo que não é cliente, ou ator sem patients.view nem medical-records.full-access que não atendeu o paciente.')]
    public function summary(Request $request, User $client): JsonResponse
    {
        $summary = $this->clientService->summary($request->user(), $client);

        return response()->json(['data' => new ClientSummaryResource($summary)]);
    }
}
