<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Resource;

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

    #[Endpoint('Agendar manutenção', 'Tira uma sala ou um equipamento de operação no período. Enquanto a janela vale, agendar naquele recurso é recusado')]
    #[Response(['data' => []], status: 201)]
    public function store(StoreMaintenanceWindowRequest $request): JsonResponse
    {
        $window = $this->maintenance->schedule($request->user(), $request->validated());

        return response()->json(['data' => new MaintenanceWindowResource($window)], 201);
    }

    #[Endpoint('Reagendar manutenção', 'Muda o período ou a observação de uma parada já marcada')]
    #[Response(['data' => []], status: 200)]
    public function update(UpdateMaintenanceWindowRequest $request, string $id): JsonResponse
    {
        $window = $this->maintenance->reschedule($request->user(), $id, $request->validated());

        return response()->json(['data' => new MaintenanceWindowResource($window)]);
    }

    #[Endpoint('Cancelar manutenção', 'Remove a parada; o recurso volta a aceitar agendamento no período')]
    #[Response([], status: 204)]
    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->maintenance->cancel($request->user(), $id);

        return response()->json(null, 204);
    }
}
