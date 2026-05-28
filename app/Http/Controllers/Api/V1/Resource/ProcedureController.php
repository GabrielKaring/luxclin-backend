<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Resource;

use App\Http\Controllers\Controller;
use App\Http\Requests\Resource\StoreProcedureRequest;
use App\Http\Requests\Resource\UpdateProcedureRequest;
use App\Http\Resources\ProcedureResource;
use App\Models\Procedure;
use App\Services\Resource\ProcedureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Procedimentos', 'Gestão de procedimentos da clínica')]
class ProcedureController extends Controller
{
    public function __construct(
        private readonly ProcedureService $procedureService,
    ) {}

    #[Endpoint('Listar procedimentos', 'Retorna procedimentos da clínica com paginação, busca e filtro por ativo')]
    #[Response(['data' => []], status: 200)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $active = match ($request->query('active')) {
            'true', '1' => true,
            'false', '0' => false,
            default => null,
        };

        $procedures = $this->procedureService->list(
            admin: $request->user(),
            search: $request->query('search'),
            active: $active,
        );

        return ProcedureResource::collection($procedures);
    }

    #[Endpoint('Criar procedimento', 'Cria novo procedimento na clínica')]
    #[Response(['data' => []], status: 201)]
    public function store(StoreProcedureRequest $request): JsonResponse
    {
        $procedure = $this->procedureService->create(
            admin: $request->user(),
            name: $request->input('name'),
            durationMinutes: (int) $request->input('duration_minutes'),
            price: (float) $request->input('price'),
            commissionType: $request->input('commission_type'),
            commissionValue: (float) $request->input('commission_value'),
            description: $request->input('description'),
            roomRequired: (bool) $request->input('room_required', false),
            availableOnline: (bool) $request->input('available_online', false),
            equipmentIds: $request->input('equipment_ids', []),
        );

        return response()->json(['data' => new ProcedureResource($procedure)], 201);
    }

    #[Endpoint('Atualizar procedimento', 'Atualiza dados do procedimento')]
    #[Response(['data' => []], status: 200)]
    public function update(UpdateProcedureRequest $request, Procedure $procedure): JsonResponse
    {
        $updated = $this->procedureService->update(
            procedure: $procedure,
            name: $request->input('name'),
            durationMinutes: (int) $request->input('duration_minutes'),
            price: (float) $request->input('price'),
            commissionType: $request->input('commission_type'),
            commissionValue: (float) $request->input('commission_value'),
            description: $request->input('description'),
            roomRequired: (bool) $request->input('room_required', false),
            availableOnline: (bool) $request->input('available_online', false),
            equipmentIds: $request->input('equipment_ids', []),
        );

        return response()->json(['data' => new ProcedureResource($updated)]);
    }

    #[Endpoint('Inativar procedimento', 'Inativa o procedimento (marca is_active=false)')]
    #[Response([], status: 204)]
    public function destroy(Request $request, Procedure $procedure): JsonResponse
    {
        $this->procedureService->deactivate($procedure);

        return response()->json(null, 204);
    }
}
