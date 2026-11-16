<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Appointment;

use App\Http\Controllers\Controller;
use App\Http\Requests\Appointment\AvailabilityRequest;
use App\Http\Requests\Appointment\CancelAppointmentRequest;
use App\Http\Requests\Appointment\IndexAppointmentRequest;
use App\Http\Requests\Appointment\StoreAppointmentRequest;
use App\Http\Requests\Appointment\UpdateAppointmentRequest;
use App\Http\Resources\AppointmentResource;
use App\Services\Appointment\AppointmentSchedulingService;
use App\Services\Financial\CommissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;

#[Group('Agendamentos', 'Agendamento com validação simultânea de recursos (permissões appointments.*)')]
class AppointmentController extends Controller
{
    private const PRICE_RULE = 'price (string decimal) sai null, com a chave presente, para quem não tem financial.view-reports, appointments.view-all nem patients.view-own-portal, como o professional pelos padrões do papel';

    private const PROFESSIONAL_INACTIVE = [
        'error' => true,
        'code' => 'VALIDATION_ERROR',
        'message' => 'Os dados fornecidos são inválidos.',
        'details' => ['professional_id' => ['O profissional está inativo.']],
    ];

    private const PROFESSIONAL_ABSENT = [
        'error' => true,
        'code' => 'VALIDATION_ERROR',
        'message' => 'Os dados fornecidos são inválidos.',
        'details' => ['professional_id' => ['O profissional estará ausente no período escolhido.']],
    ];

    private const RESOURCE_BUSY = [
        'error' => true,
        'code' => 'RESOURCE_CONFLICT',
        'message' => 'Laser 1 está reservado das 15:00 às 16:00.',
        'conflict' => 'equipment',
        'resource' => [
            'id' => '01a13b6d-c3cf-71bb-b96f-3777453cfff6',
            'name' => 'Laser 1',
            'starts_at' => '2026-09-10T18:00:00.000000Z',
            'ends_at' => '2026-09-10T19:00:00.000000Z',
        ],
        'suggestions' => ['2026-09-10T19:00:00.000000Z', '2026-09-10T19:30:00.000000Z', '2026-09-10T20:00:00.000000Z'],
    ];

    private const REMINDER_FIELD = 'Lembrete por e-mail da véspera. null quando não houve rotina para o atendimento (lembrete desligado na clínica, atendimento criado depois das 10h da véspera, véspera ainda não chegou ou atendimento que deixou de valer antes do envio), o que não é falha. Senão, status (queued, sent ou not_sent), reason (só em not_sent: quota_exhausted, missing_email, undeliverable_address ou delivery_failed) e sent_at (ISO 8601, só em sent)';

    private const SHOW_EXAMPLE = [
        'id' => '01a13b6d-c3cf-71bb-b96f-3777453cf001',
        'status' => 'confirmed',
        'starts_at' => '2026-10-28T13:00:00.000000Z',
        'ends_at' => '2026-10-28T14:00:00.000000Z',
        'price' => '250.00',
        'notes' => null,
        'review_reason' => null,
        'cancelled_at' => null,
        'cancellation_reason' => null,
        'late_cancellation' => false,
        'client_id' => '01a13b6d-c3cf-71bb-b96f-3777453cf002',
        'professional_id' => '01a13b6d-c3cf-71bb-b96f-3777453cf003',
        'procedure_id' => '01a13b6d-c3cf-71bb-b96f-3777453cf004',
        'room_id' => '01a13b6d-c3cf-71bb-b96f-3777453cf005',
        'equipment_ids' => [],
        'client' => ['id' => '01a13b6d-c3cf-71bb-b96f-3777453cf002', 'name' => 'Maria Souza'],
        'professional' => ['id' => '01a13b6d-c3cf-71bb-b96f-3777453cf003', 'name' => 'Ana Lima'],
        'procedure' => ['id' => '01a13b6d-c3cf-71bb-b96f-3777453cf004', 'name' => 'Limpeza de pele', 'duration_minutes' => 60],
        'room' => ['id' => '01a13b6d-c3cf-71bb-b96f-3777453cf005', 'name' => 'Sala 1'],
        'reminder' => ['status' => 'sent', 'reason' => null, 'sent_at' => '2026-10-27T13:00:04.000000Z'],
        'generates_commission' => true,
        'created_at' => '2026-10-20T12:00:00.000000Z',
    ];

    public function __construct(
        private readonly AppointmentSchedulingService $scheduling,
        private readonly CommissionService $commissions,
    ) {}

    #[Endpoint('Listar agenda', 'Lista os agendamentos de um dia (ou intervalo) para a grade de agenda. Exige appointments.view-all ou appointments.view-own. Sem appointments.view-all, saem só os agendamentos do próprio profissional, em qualquer status, e o professional_id da query é ignorado sem erro. '.self::PRICE_RULE)]
    #[Response(['data' => []], status: 200)]
    public function index(IndexAppointmentRequest $request): AnonymousResourceCollection
    {
        $appointments = $this->scheduling->list(
            actor: $request->user(),
            from: $request->query('date'),
            to: $request->query('to'),
            professionalId: $request->query('professional_id'),
        );

        return AppointmentResource::collection($appointments);
    }

    #[Endpoint('Atendimentos não finalizados', 'Lista os atendimentos em andamento (in_progress) cujo término passou há mais de 60 minutos sem o prontuário finalizado; finalizar o prontuário conclui o atendimento e o tira da lista. Exige medical-records.create. Com medical-records.full-access saem os da clínica inteira; sem ela, só os do próprio profissional. Cada item traz client, professional, procedure, room e equipment_ids. Sem parâmetros. Devolve no máximo 50, por starts_at ascendente. '.self::PRICE_RULE)]
    #[Response(['data' => [], 'meta' => ['total' => 0]], status: 200)]
    #[ResponseField('meta.total', 'integer', 'Quantos atendimentos não finalizados existem no recorte do ator, inclusive os que passam do limite de 50 da lista')]
    public function unfinished(Request $request): AnonymousResourceCollection
    {
        $unfinished = $this->scheduling->unfinished($request->user());

        return AppointmentResource::collection($unfinished->appointments)
            ->additional(['meta' => ['total' => $unfinished->total]]);
    }

    #[Endpoint('Detalhar agendamento', 'Retorna um agendamento com client, professional, procedure, room e equipment_ids. Exige appointments.view-all ou appointments.view-own; sem appointments.view-all, só o agendamento do próprio profissional. generates_commission diz se finalizar o prontuário deste atendimento vai lançar comissão; só o detalhe traz o campo. '.self::PRICE_RULE)]
    #[Response(['data' => self::SHOW_EXAMPLE], status: 200)]
    #[ResponseField('data.reminder', 'object', self::REMINDER_FIELD, nullable: true)]
    #[ResponseField('data.generates_commission', 'boolean', 'Se finalizar o prontuário deste atendimento lança comissão: true quando a clínica trabalha com comissão (uses_commission) e o plano cobre o módulo financeiro na data do atendimento (starts_at a partir de financial_module_since). Mesmo predicado do finalizar')]
    #[Response(['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.'], status: 404, description: 'Agendamento inexistente, de outra clínica, ou de outro profissional quando o ator não tem appointments.view-all.')]
    public function show(Request $request, string $id): JsonResponse
    {
        $appointment = $this->scheduling->show($request->user(), $id);
        $resource = new AppointmentResource($appointment->load(['client', 'professional', 'procedure', 'room', 'equipment', 'reminder']));

        return response()->json([
            'data' => $resource->withCommissionForecast($this->commissions->generatesCommissionFor($appointment)),
        ]);
    }

    #[Endpoint('Criar agendamento', 'Cria um agendamento validando profissional, sala e todos os equipamentos do procedimento, que ficam reservados no horário (equipment_ids na resposta). Equipamento do procedimento inativo dá 422 em procedure_id ("O equipamento <nome> está inativo."), e sala que não abriga um equipamento fixo do procedimento dá 422 em room_id ("A sala selecionada não é compatível com o equipamento <nome>."). Profissional inativo dá 422 em professional_id, e o intervalo que se sobrepõe a uma ausência do profissional também; encostar no início ou no fim da ausência é aceito. Profissional, sala ou equipamento já ocupado dá 409 com conflict (o tipo), resource (o recurso e o intervalo do agendamento que o ocupa, o de início mais cedo) e a mensagem com o nome e o horário no fuso da clínica; resource fica de fora quando o agendamento concorrente que venceu a disputa não é mais encontrado. '.self::PRICE_RULE)]
    #[Response(['data' => []], status: 201)]
    #[Response(self::PROFESSIONAL_INACTIVE, status: 422)]
    #[Response(self::PROFESSIONAL_ABSENT, status: 422)]
    #[Response(self::RESOURCE_BUSY, status: 409)]
    public function store(StoreAppointmentRequest $request): JsonResponse
    {
        $appointment = $this->scheduling->create($request->user(), $request->validated());

        return response()->json([
            'data' => new AppointmentResource($appointment->load(['client', 'professional', 'procedure', 'room', 'equipment', 'reminder'])),
        ], 201);
    }

    #[Endpoint('Editar agendamento', 'Reagenda/edita um agendamento revalidando profissional, sala e todos os equipamentos do procedimento; a reserva de equipamentos acompanha o novo horário e o procedimento. Equipamento do procedimento inativo dá 422 em procedure_id ("O equipamento <nome> está inativo."), e sala que não abriga um equipamento fixo do procedimento dá 422 em room_id ("A sala selecionada não é compatível com o equipamento <nome>."). Trocar para um profissional inativo dá 422 em professional_id; manter o profissional que já está no agendamento, mesmo inativo, é aceito, para remarcar o que foi para revisão. Trocar o profissional ou o intervalo para cima de uma ausência do profissional dá 422 em professional_id; mantidos os dois, a edição passa mesmo que o agendamento já caia numa ausência. O conflito de recurso dá o mesmo 409 da criação, com conflict e resource; o próprio agendamento editado não conta como conflito. '.self::PRICE_RULE)]
    #[Response(['data' => []], status: 200)]
    #[Response(self::PROFESSIONAL_INACTIVE, status: 422)]
    #[Response(self::PROFESSIONAL_ABSENT, status: 422)]
    #[Response(self::RESOURCE_BUSY, status: 409)]
    #[Response(['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.'], status: 404, description: 'Agendamento inexistente, de outra clínica, ou identificador que não é UUID.')]
    public function update(UpdateAppointmentRequest $request, string $id): JsonResponse
    {
        $appointment = $this->scheduling->update($request->user(), $id, $request->validated());

        return response()->json([
            'data' => new AppointmentResource($appointment->load(['client', 'professional', 'procedure', 'room', 'equipment', 'reminder'])),
        ]);
    }

    #[Endpoint('Disponibilidade', 'Retorna os slots livres do dia considerando profissional, sala e equipamentos. Só entram as salas compatíveis com o procedimento: a interseção das salas que abrigam os equipamentos exigidos, em que equipamento portátil (sem sala) não restringe; procedimento sem equipamento considera todas as salas ativas. O horário só é oferecido com todos os equipamentos exigidos livres. Horário que se sobrepõe a ausência do profissional, a manutenção de algum equipamento do procedimento ou a manutenção de todas as salas compatíveis não é oferecido. Profissional inativo ou sem perfil profissional na clínica, ou equipamento do procedimento inativo, devolve lista vazia. Os horários saem em UTC (ISO 8601 com Z)')]
    #[Response(['data' => ['2026-07-10T17:00:00.000000Z']], status: 200)]
    public function availability(AvailabilityRequest $request): JsonResponse
    {
        $slots = $this->scheduling->availability(
            actor: $request->user(),
            professionalId: $request->query('professional_id'),
            procedureId: $request->query('procedure_id'),
            date: $request->query('date'),
        );

        return response()->json(['data' => $slots]);
    }

    #[Endpoint('Confirmar agendamento', 'Move o agendamento pendente para confirmed. '.self::PRICE_RULE)]
    #[Response(['data' => []], status: 200)]
    public function confirm(Request $request, string $id): JsonResponse
    {
        $appointment = $this->scheduling->confirm($request->user(), $id);

        return response()->json(['data' => new AppointmentResource($appointment)]);
    }

    #[Endpoint('Cancelar agendamento', 'Cancela um agendamento com motivo obrigatório. '.self::PRICE_RULE)]
    #[Response(['data' => []], status: 200)]
    public function cancel(CancelAppointmentRequest $request, string $id): JsonResponse
    {
        $appointment = $this->scheduling->cancel($request->user(), $id, $request->input('reason'));

        return response()->json(['data' => new AppointmentResource($appointment)]);
    }

    #[Endpoint('Marcar falta', 'Move o agendamento que já começou para no_show. O intervalo deixa de bloquear a agenda, e o que dele ainda respeita a antecedência mínima volta a aceitar reserva. '.self::PRICE_RULE)]
    #[Response(['data' => []], status: 200)]
    public function noShow(Request $request, string $id): JsonResponse
    {
        $appointment = $this->scheduling->markNoShow($request->user(), $id);

        return response()->json(['data' => new AppointmentResource($appointment)]);
    }

    #[Endpoint('Iniciar atendimento', 'Move o agendamento para in_progress (check-in). Sem appointments.view-all, só o profissional do agendamento faz o check-in. '.self::PRICE_RULE)]
    #[Response(['data' => []], status: 200)]
    #[Response(['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.'], status: 404, description: 'Agendamento inexistente, de outra clínica, ou de outro profissional quando o ator não tem appointments.view-all.')]
    public function checkIn(Request $request, string $id): JsonResponse
    {
        $appointment = $this->scheduling->checkIn($request->user(), $id);

        return response()->json(['data' => new AppointmentResource($appointment)]);
    }
}
