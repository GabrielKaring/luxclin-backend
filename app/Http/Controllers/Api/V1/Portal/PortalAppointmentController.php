<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Portal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\PortalStoreAppointmentRequest;
use App\Models\Appointment;
use App\Services\Appointment\AppointmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group("Portal do Cliente", "Endpoints do portal self-service do paciente")]
class PortalAppointmentController extends Controller
{
    public function __construct(
        private readonly AppointmentService $appointmentService,
    ) {
    }

    #[Endpoint("Meus agendamentos", "Lista os agendamentos do cliente autenticado")]
    #[Response(['data' => []], status: 200)]
    public function index(Request $request): JsonResponse
    {
        $appointments = Appointment::with(['procedure:id,name,duration_minutes', 'professional:id,name'])
            ->where('client_id', $request->user()->id)
            ->orderByDesc('starts_at')
            ->paginate(15);

        return response()->json(['data' => $appointments]);
    }

    #[Endpoint("Agendar procedimento", "Cria um agendamento online (apenas procedimentos available_online)")]
    #[Response(['data' => []], status: 201)]
    public function store(PortalStoreAppointmentRequest $request): JsonResponse
    {
        $appointment = $this->appointmentService->create(
            clinicId: $request->user()->clinic_id,
            data: array_merge($request->validated(), [
                'client_id' => $request->user()->id,
            ]),
        );

        return response()->json(['data' => $appointment->load(['procedure', 'professional'])], 201);
    }

    #[Endpoint("Cancelar agendamento", "Cancela um agendamento com validação de 24h de antecedência")]
    #[Response(['data' => []], status: 200)]
    public function cancel(Request $request, string $id): JsonResponse
    {
        $appointment = Appointment::where('client_id', $request->user()->id)
            ->findOrFail($id);

        $appointment = $this->appointmentService->cancel($appointment, fromPortal: true);

        return response()->json(['data' => $appointment]);
    }
}
