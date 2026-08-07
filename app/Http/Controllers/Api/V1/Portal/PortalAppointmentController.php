<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Portal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\PortalStoreAppointmentRequest;
use App\Http\Resources\ClientAppointmentResource;
use App\Models\Appointment;
use App\Services\Appointment\AppointmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Portal do Cliente', 'Endpoints do portal self-service do paciente')]
class PortalAppointmentController extends Controller
{
    public function __construct(
        private readonly AppointmentService $appointmentService,
    ) {}

    #[Endpoint('Meus agendamentos', 'Lista os agendamentos do cliente autenticado')]
    #[Response(['data' => []], status: 200)]
    public function index(Request $request): JsonResponse
    {
        $appointments = $this->appointmentService->listForClient($request->user()->id);

        return response()->json([
            'data' => $appointments->through(
                fn (Appointment $appointment): ClientAppointmentResource => new ClientAppointmentResource($appointment),
            ),
        ]);
    }

    #[Endpoint('Agendar procedimento', 'Cria um agendamento online. Só aceita procedimentos com available_online = true; os demais são recusados com 422 em procedure_id.')]
    #[Response(['data' => []], status: 201)]
    #[Response([
        'error' => true,
        'code' => 'VALIDATION_ERROR',
        'message' => 'Os dados fornecidos são inválidos.',
        'details' => ['procedure_id' => ['Este procedimento não está disponível para agendamento online.']],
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

    #[Endpoint('Cancelar agendamento', 'Cancela um agendamento com validação de 24h de antecedência')]
    #[Response(['data' => []], status: 200)]
    public function cancel(Request $request, string $id): JsonResponse
    {
        $appointment = $this->appointmentService->cancelForClient($request->user()->id, $id);

        return response()->json(['data' => new ClientAppointmentResource($appointment)]);
    }
}
