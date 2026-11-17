<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Professional\ProfessionalAbsenceRequest;
use App\Http\Resources\ProfessionalAbsenceResource;
use App\Models\User;
use App\Services\Professional\ProfessionalAbsenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;

#[Group('Profissionais')]
class ProfessionalAbsenceController extends Controller
{
    private const EXAMPLE = [
        'id' => 'uuid',
        'starts_at' => '2026-10-05T03:00:00.000000Z',
        'ends_at' => '2026-10-10T03:00:00.000000Z',
        'reason' => 'Férias',
    ];

    private const APPOINTMENTS_CONFLICT = [
        'error' => true,
        'code' => 'RESOURCE_CONFLICT',
        'message' => 'O profissional tem agendamentos pendentes ou confirmados no período da ausência.',
        'conflict' => 'appointments',
        'suggestions' => [],
        'appointments_count' => 2,
    ];

    public function __construct(
        private readonly ProfessionalAbsenceService $absences,
    ) {}

    #[Endpoint('Listar ausências do profissional', 'Ausências que ainda não terminaram, pela data de início. Usuário de outra clínica ou sem perfil profissional dá 404')]
    #[Response(['data' => [self::EXAMPLE]], status: 200)]
    #[ResponseField('data.starts_at', 'string', 'Início da ausência, em UTC')]
    #[ResponseField('data.ends_at', 'string', 'Fim da ausência, em UTC')]
    #[ResponseField('data.reason', 'string', 'Motivo', nullable: true)]
    public function index(User $professional): AnonymousResourceCollection
    {
        return ProfessionalAbsenceResource::collection($this->absences->list($professional));
    }

    #[Endpoint('Marcar ausência do profissional', 'Registra um período em que o profissional não atende. O período é lido no fuso da clínica. Sobrepor outra ausência do mesmo profissional dá 422; sobrepor agendamentos pendentes ou confirmados dele dá 409 com appointments_count, e cancelados, faltas, concluídos e em atendimento não barram. Quando o profissional é o owner, quem não tem users.manage recebe 403')]
    #[Response(['data' => self::EXAMPLE], status: 201)]
    #[Response(self::APPOINTMENTS_CONFLICT, status: 409, description: 'agendamentos abertos no período')]
    public function store(ProfessionalAbsenceRequest $request, User $professional): JsonResponse
    {
        $absence = $this->absences->schedule($professional, $request->validated());

        return response()->json(['data' => new ProfessionalAbsenceResource($absence)], 201);
    }

    #[Endpoint('Alterar ausência do profissional', 'Muda o período ou o motivo, com as mesmas regras do cadastro; a própria ausência não conta como sobreposição. Ausência de outro profissional ou de outra clínica dá 404. Quando o profissional é o owner, quem não tem users.manage recebe 403')]
    #[Response(['data' => self::EXAMPLE], status: 200)]
    #[Response(self::APPOINTMENTS_CONFLICT, status: 409, description: 'agendamentos abertos no período')]
    public function update(ProfessionalAbsenceRequest $request, User $professional, string $absence): JsonResponse
    {
        $updated = $this->absences->reschedule($professional, $absence, $request->validated());

        return response()->json(['data' => new ProfessionalAbsenceResource($updated)]);
    }

    #[Endpoint('Excluir ausência do profissional', 'Remove a ausência. Ausência de outro profissional ou de outra clínica dá 404. Quando o profissional é o owner, quem não tem users.manage recebe 403')]
    #[Response([], status: 204)]
    public function destroy(User $professional, string $absence): JsonResponse
    {
        $this->absences->cancel($professional, $absence);

        return response()->json(null, 204);
    }
}
