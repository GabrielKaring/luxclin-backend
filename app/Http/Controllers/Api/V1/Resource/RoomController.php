<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Resource;

use App\Http\Controllers\Controller;
use App\Http\Requests\Resource\IndexRoomRequest;
use App\Http\Requests\Resource\StoreRoomRequest;
use App\Http\Requests\Resource\UpdateRoomRequest;
use App\Http\Resources\RoomResource;
use App\Models\Room;
use App\Services\Resource\RoomService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Salas', 'Gestão de salas da clínica')]
class RoomController extends Controller
{
    public function __construct(
        private readonly RoomService $roomService,
    ) {}

    #[Endpoint('Listar salas', 'Retorna salas da clínica com paginação, busca e filtro por ativo')]
    #[Response(['data' => []], status: 200)]
    public function index(IndexRoomRequest $request): AnonymousResourceCollection
    {
        $rooms = $this->roomService->list(
            admin: $request->user(),
            perPage: $request->perPage(),
            search: $request->query('search'),
            active: $request->activeFilter(),
        );

        return RoomResource::collection($rooms);
    }

    #[Endpoint('Criar sala', 'Cria nova sala na clínica')]
    #[Response(['data' => []], status: 201)]
    public function store(StoreRoomRequest $request): JsonResponse
    {
        $room = $this->roomService->create(
            admin: $request->user(),
            name: $request->input('name'),
            capacity: (int) $request->input('capacity'),
        );

        return response()->json(['data' => new RoomResource($room)], 201);
    }

    #[Endpoint('Atualizar sala', 'Atualiza nome e capacidade da sala')]
    #[Response(['data' => []], status: 200)]
    public function update(UpdateRoomRequest $request, Room $room): JsonResponse
    {
        $updated = $this->roomService->update(
            admin: $request->user(),
            room: $room,
            name: $request->input('name'),
            capacity: (int) $request->input('capacity'),
        );

        return response()->json(['data' => new RoomResource($updated)]);
    }

    #[Endpoint('Ocupação das salas', 'Quanto do expediente de hoje já está comprometido, no total e por sala, mais o atendimento em curso em cada uma. A taxa é minuto ocupado sobre minuto disponível (janela de funcionamento × salas ativas) e vem nula em dia fechado, que não tem denominador. Atendimento sem sala não entra na conta: ocupa o profissional, não o recurso físico')]
    #[Response(['data' => [
        'date' => '2026-08-28',
        'rate' => 72,
        'busy_minutes' => 950,
        'available_minutes' => 1320,
        'rooms' => [
            [
                'id' => '01900000-0000-7000-8000-000000000003',
                'name' => 'Sala 1',
                'rate' => 82,
                'busy_minutes' => 270,
                'in_use' => [
                    'appointment_id' => '01900000-0000-7000-8000-000000000009',
                    'client_name' => 'Helena Vidal',
                    'professional_name' => 'Carolina Mendes',
                    'ends_at' => '2026-08-28T14:15:00+00:00',
                ],
            ],
        ],
    ]], status: 200)]
    public function occupancy(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->roomService->occupancyToday($request->user())]);
    }

    #[Endpoint('Excluir sala', 'Exclusão lógica: a sala sai dos cadastros e o histórico que aponta para ela é preservado')]
    #[Response([], status: 204)]
    public function destroy(Room $room): JsonResponse
    {
        $this->roomService->delete($room);

        return response()->json(null, 204);
    }

    #[Endpoint('Inativar sala', 'Inativa a sala (marca is_active=false)')]
    #[Response(['data' => []], status: 200)]
    public function deactivate(Room $room): JsonResponse
    {
        $deactivated = $this->roomService->deactivate($room);

        return response()->json(['data' => new RoomResource($deactivated)]);
    }

    #[Endpoint('Reativar sala', 'Reativa a sala (marca is_active=true)')]
    #[Response(['data' => []], status: 200)]
    public function activate(Room $room): JsonResponse
    {
        $activated = $this->roomService->activate($room);

        return response()->json(['data' => new RoomResource($activated)]);
    }
}
