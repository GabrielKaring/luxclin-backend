<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Resource;

use App\Http\Controllers\Controller;
use App\Http\Requests\Resource\StoreEquipmentRequest;
use App\Http\Requests\Resource\UpdateEquipmentRequest;
use App\Http\Resources\EquipmentLookupResource;
use App\Http\Resources\EquipmentResource;
use App\Models\Equipment;
use App\Services\Resource\EquipmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Equipamentos', 'Gestão de equipamentos da clínica')]
class EquipmentController extends Controller
{
    public function __construct(
        private readonly EquipmentService $equipmentService,
    ) {}

    #[Endpoint('Listar equipamentos', 'Retorna equipamentos da clínica com paginação e busca opcional. Cada item traz sessions_count conta só os atendimentos completed que reservaram o equipamento')]
    #[Response(['data' => []], status: 200)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $equipment = $this->equipmentService->list(
            admin: $request->user(),
            search: $request->query('search'),
        );

        return EquipmentResource::collection($equipment);
    }

    #[Endpoint('Listar equipamentos para seleção', 'Lista os equipamentos ativos da clínica, ordenados por nome, sem paginação')]
    #[Response(['data' => [['id' => 'uuid', 'name' => 'Laser CO2']]], status: 200)]
    public function lookup(Request $request): AnonymousResourceCollection
    {
        return EquipmentLookupResource::collection(
            $this->equipmentService->listForLookup($request->user())
        );
    }

    #[Endpoint('Criar equipamento', 'Cria novo equipamento na clínica. A resposta traz sessions_count conta só os atendimentos completed que reservaram o equipamento (0 no equipamento novo)')]
    #[Response(['data' => []], status: 201)]
    public function store(StoreEquipmentRequest $request): JsonResponse
    {
        $equipment = $this->equipmentService->create(
            admin: $request->user(),
            name: $request->input('name'),
            model: $request->input('model'),
            serialNumber: $request->input('serial_number'),
            roomId: $request->input('room_id'),
        );

        return response()->json(['data' => new EquipmentResource($equipment)], 201);
    }

    #[Endpoint('Atualizar equipamento', 'Atualiza dados do equipamento. A resposta traz sessions_count conta só os atendimentos completed que reservaram o equipamento')]
    #[Response(['data' => []], status: 200)]
    public function update(UpdateEquipmentRequest $request, Equipment $equipment): JsonResponse
    {
        $updated = $this->equipmentService->update(
            admin: $request->user(),
            equipment: $equipment,
            name: $request->input('name'),
            model: $request->input('model'),
            serialNumber: $request->input('serial_number'),
            roomId: $request->input('room_id'),
        );

        return response()->json(['data' => new EquipmentResource($updated)]);
    }

    #[Endpoint('Excluir equipamento', 'Exclusão lógica: o equipamento sai dos cadastros e o histórico que aponta para ele é preservado')]
    #[Response([], status: 204)]
    public function destroy(Equipment $equipment): JsonResponse
    {
        $this->equipmentService->delete($equipment);

        return response()->json(null, 204);
    }

    #[Endpoint('Inativar equipamento', 'Inativa o equipamento (marca is_active=false). A resposta traz sessions_count conta só os atendimentos completed que reservaram o equipamento')]
    #[Response(['data' => []], status: 200)]
    public function deactivate(Equipment $equipment): JsonResponse
    {
        $deactivated = $this->equipmentService->deactivate($equipment);

        return response()->json(['data' => new EquipmentResource($deactivated)]);
    }

    #[Endpoint('Reativar equipamento', 'Reativa o equipamento (marca is_active=true). A resposta traz sessions_count conta só os atendimentos completed que reservaram o equipamento')]
    #[Response(['data' => []], status: 200)]
    public function activate(Equipment $equipment): JsonResponse
    {
        $activated = $this->equipmentService->activate($equipment);

        return response()->json(['data' => new EquipmentResource($activated)]);
    }
}
