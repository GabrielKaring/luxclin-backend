<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * Quais salas um procedimento aceita: a interseção das salas que abrigam os
 * equipamentos exigidos. Equipamento portátil (sem sala) não restringe, e
 * procedimento sem equipamento aceita qualquer sala ativa. Equipamentos fixos
 * em salas diferentes deixam a interseção vazia e o procedimento inagendável.
 *
 * Fonte única para o lookup do formulário, a validação do agendamento e a
 * disponibilidade — o backend só aceita a sala que o formulário poderia ter
 * oferecido.
 */
class ProcedureRoomCompatibility
{
    public function __construct(
        private readonly RoomRepositoryInterface $rooms,
        private readonly EquipmentRepositoryInterface $equipment,
        private readonly ProcedureRepositoryInterface $procedures,
    ) {}

    /**
     * @return Collection<int, Room>
     */
    public function compatibleRooms(string $clinicId, Procedure $procedure): Collection
    {
        $fixedRoomIds = $this->requiredEquipment($clinicId, $procedure)
            ->pluck('room_id')
            ->filter()
            ->unique();

        if ($fixedRoomIds->isEmpty()) {
            return $this->rooms->activeForClinic($clinicId);
        }

        $room = $fixedRoomIds->count() === 1
            ? $this->rooms->findActiveForClinic($clinicId, $fixedRoomIds->first())
            : null;

        return $room !== null
            ? new Collection([$room])
            : new Collection;
    }

    public function equipmentOutsideRoom(string $clinicId, Procedure $procedure, string $roomId): ?Equipment
    {
        return $this->requiredEquipment($clinicId, $procedure)->first(
            fn (Equipment $equipment): bool => $equipment->room_id !== null
                && strcasecmp($equipment->room_id, $roomId) !== 0
        );
    }

    /**
     * @return Collection<int, Equipment>
     */
    private function requiredEquipment(string $clinicId, Procedure $procedure): Collection
    {
        $ids = $this->procedures->equipmentIds($procedure);

        return $ids === []
            ? new Collection
            : $this->equipment->findManyForClinic($clinicId, $ids);
    }
}
