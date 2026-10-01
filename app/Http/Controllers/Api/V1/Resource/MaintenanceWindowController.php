<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Resource;

use App\Enums\ClinicResourceType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Resource\StoreMaintenanceWindowRequest;
use App\Http\Requests\Resource\UpdateMaintenanceWindowRequest;
use App\Http\Resources\MaintenanceWindowResource;
use App\Services\Resource\MaintenanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Manutenção', 'Paradas programadas de sala e equipamento')]
class MaintenanceWindowController extends Controller
{
    public function __construct(
        private readonly MaintenanceService $maintenance,
    ) {}

    #[Endpoint('Listar manutenções', 'Paradas da clínica com o recurso afetado: primeiro as vigentes e futuras, pela data de início; depois as encerradas, da que terminou por último para a mais antiga')]
    #[Response(['data' => []], status: 200)]
    public function index(Request $request): AnonymousResourceCollection
    {
        return MaintenanceWindowResource::collection($this->maintenance->list($request->user()));
    }

    #[Endpoint('Agendar manutenção', 'Tira uma sala ou um equipamento de operação no período. Enquanto a janela vale, agendar naquele recurso é recusado. Na sala, os agendamentos pendentes ou confirmados que caem no período e ainda não começaram voltam para pendente com o motivo em review_reason; flagged_for_review diz quantos foram marcados (sempre 0 em equipamento)')]
    #[Response([
        'data' => [
            'id' => '01900000-0000-7000-8000-000000000010',
            'resource' => ['type' => 'room', 'id' => '01900000-0000-7000-8000-000000000003'],
            'starts_at' => '2026-05-25T11:00:00.000000Z',
            'ends_at' => '2026-05-28T21:00:00.000000Z',
            'notes' => 'Troca da lâmpada do laser.',
            'created_at' => '2026-05-20T13:00:00.000000Z',
            'flagged_for_review' => 2,
        ],
    ], status: 201)]
    public function store(StoreMaintenanceWindowRequest $request): JsonResponse
    {
        $schedule = $this->maintenance->schedule(
            $request->user(),
            $request->enum('maintainable_type', ClinicResourceType::class),
            $request->validated(),
        );

        return response()->json([
            'data' => (new MaintenanceWindowResource($schedule->window))->withFlaggedForReview($schedule->flaggedForReview),
        ], 201);
    }

    #[Endpoint('Reagendar manutenção', 'Muda o período ou a observação de uma parada já marcada. Na sala, os agendamentos pendentes ou confirmados que caem no novo período e ainda não começaram voltam para pendente com o motivo em review_reason, e flagged_for_review diz quantos foram marcados; quem foi marcado pelo período anterior continua marcado')]
    #[Response([
        'data' => [
            'id' => '01900000-0000-7000-8000-000000000010',
            'resource' => ['type' => 'room', 'id' => '01900000-0000-7000-8000-000000000003'],
            'starts_at' => '2026-05-25T11:00:00.000000Z',
            'ends_at' => '2026-05-28T21:00:00.000000Z',
            'notes' => 'Troca da lâmpada do laser.',
            'created_at' => '2026-05-20T13:00:00.000000Z',
            'flagged_for_review' => 2,
        ],
    ], status: 200)]
    public function update(UpdateMaintenanceWindowRequest $request, string $id): JsonResponse
    {
        $schedule = $this->maintenance->reschedule($request->user(), $id, $request->validated());

        return response()->json([
            'data' => (new MaintenanceWindowResource($schedule->window))->withFlaggedForReview($schedule->flaggedForReview),
        ]);
    }

    #[Endpoint('Cancelar manutenção', 'Remove a parada; o recurso volta a aceitar agendamento no período')]
    #[Response([], status: 204)]
    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->maintenance->cancel($request->user(), $id);

        return response()->json(null, 204);
    }
}
