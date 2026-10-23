<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Portal;

use App\DTOs\Portal\ClientAppointmentFilters;
use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\PortalAvailabilityRequest;
use App\Http\Requests\Portal\PortalIndexAppointmentRequest;
use App\Http\Requests\Portal\PortalStoreAppointmentRequest;
use App\Http\Resources\ClientAppointmentResource;
use App\Models\Appointment;
use App\Services\Appointment\AppointmentSchedulingService;
use App\Services\Appointment\AppointmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Portal do Cliente', 'Endpoints do portal self-service do paciente')]
class PortalAppointmentController extends Controller
{
    private const PRICE_RULE = 'price (string decimal) sai preenchido: o paciente vê o preço dos próprios agendamentos';

    public function __construct(
        private readonly AppointmentService $appointmentService,
        private readonly AppointmentSchedulingService $scheduling,
    ) {}

    #[Endpoint('Meus agendamentos', 'Lista os agendamentos do cliente autenticado. `scope` recorta por tempo e `status` por situação — os dois eixos são independentes e se combinam. '.self::PRICE_RULE)]
    #[Response(['data' => []], status: 200)]
    public function index(PortalIndexAppointmentRequest $request): JsonResponse
    {
        $appointments = $this->appointmentService->listForClient(
            $request->user()->id,
            ClientAppointmentFilters::fromRequest($request),
        );

        return response()->json([
            'data' => $appointments->through(
                fn (Appointment $appointment): ClientAppointmentResource => new ClientAppointmentResource($appointment),
            ),
        ]);
    }

    #[Endpoint('Horários disponíveis', 'Lista os horários livres do dia para o procedimento escolhido. O profissional devolvido é quem atenderia o horário; a tela o apresenta como informação, não como escolha, e o devolve ao agendar. Só entram as salas compatíveis com o procedimento: a interseção das salas que abrigam os equipamentos exigidos, em que equipamento portátil (sem sala) não restringe; procedimento sem equipamento considera todas as salas ativas. O horário só é oferecido com todos os equipamentos exigidos livres. Horário que se sobrepõe a ausência do profissional, a manutenção de algum equipamento do procedimento ou a manutenção de todas as salas compatíveis não é oferecido. Dia fechado na grade da clínica ou equipamento do procedimento inativo devolve lista vazia. O starts_at sai em UTC (ISO 8601 com Z), e o agendamento aceita esse valor como veio.')]
    #[Response(['data' => [['starts_at' => '2026-09-10T12:00:00.000000Z', 'professional' => ['id' => 'uuid', 'name' => 'Ana Lima']]]], status: 200)]
    public function availability(PortalAvailabilityRequest $request): JsonResponse
    {
        $slots = $this->scheduling->availabilityForClient(
            client: $request->user(),
            procedureId: $request->validated('procedure_id'),
            date: $request->validated('date'),
        );

        return response()->json(['data' => $slots]);
    }

    #[Endpoint('Agendar procedimento', 'Cria um agendamento online. Só aceita procedimentos com available_online = true; os demais são recusados com 422 em procedure_id. O professional_id enviado inativo ou que não realiza o procedimento dá 422 em professional_id. Se o enviado não puder atender o horário (ausência ou agenda ocupada), outro profissional ativo, habilitado e com perfil profissional na clínica assume, então o professional da resposta pode ser diferente do enviado. Quando ninguém atende o horário, inclusive pela ausência do enviado, a recusa sai em 422 em starts_at. '.self::PRICE_RULE)]
    #[Response(['data' => []], status: 201)]
    #[Response([
        'error' => true,
        'code' => 'VALIDATION_ERROR',
        'message' => 'Os dados fornecidos são inválidos.',
        'details' => ['procedure_id' => ['Este procedimento não está disponível para agendamento online.']],
    ], status: 422)]
    #[Response([
        'error' => true,
        'code' => 'VALIDATION_ERROR',
        'message' => 'Os dados fornecidos são inválidos.',
        'details' => ['starts_at' => ['O profissional estará ausente no período escolhido.']],
    ], status: 422)]
    public function store(PortalStoreAppointmentRequest $request): JsonResponse
    {
        $appointment = $this->appointmentService->create(
            clinicId: $request->user()->clinic_id,
            data: array_merge($request->validated(), [
                'client_id' => $request->user()->id,
            ]),
        );

        return response()->json([
            'data' => new ClientAppointmentResource($appointment->load(['procedure', 'professional'])),
        ], 201);
    }

    #[Endpoint('Cancelar meu agendamento', 'Cancela um agendamento com validação de 24h de antecedência. '.self::PRICE_RULE)]
    #[Response(['data' => []], status: 200)]
    public function cancel(Request $request, string $id): JsonResponse
    {
        $appointment = $this->appointmentService->cancelForClient($request->user()->id, $id);

        return response()->json(['data' => new ClientAppointmentResource($appointment)]);
    }
}
