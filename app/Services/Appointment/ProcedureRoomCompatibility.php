<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\Models\Procedure;
use App\Models\Room;
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * Quais salas um procedimento aceita. A compatibilidade é derivada do
 * equipamento exigido: a sala compatível é a que abriga o equipamento.
 * Procedimento sem equipamento (ou equipamento portátil, sem sala definida)
 * aceita qualquer sala ativa da clínica.
 *
 * Fonte única para o lookup do formulário e para a validação do agendamento —
 * o backend só aceita a sala que o formulário poderia ter oferecido.
 */
class ProcedureRoomCompatibility
{
    public function __construct(
        private readonly RoomRepositoryInterface $rooms,
        private readonly EquipmentRepositoryInterface $equipment,
    ) {}

    /**
     * @return Collection<int, Room>
     */
    public function compatibleRooms(string $clinicId, Procedure $procedure): Collection
    {
        $requiredRoomId = $this->requiredRoomId($clinicId, $procedure);

        if ($requiredRoomId === null) {
            return $this->rooms->activeForClinic($clinicId);
        }

        $room = $this->rooms->findActiveForClinic($clinicId, $requiredRoomId);

        return $room !== null
            ? new Collection([$room])
            : new Collection;
    }

    public function accepts(string $clinicId, Procedure $procedure, string $roomId): bool
    {
        $requiredRoomId = $this->requiredRoomId($clinicId, $procedure);

        if ($requiredRoomId !== null && $requiredRoomId !== $roomId) {
            return false;
        }

        return $this->rooms->findActiveForClinic($clinicId, $roomId) !== null;
    }

    /**
     * Sala que o procedimento exige, ou null quando qualquer sala ativa serve.
     */
    private function requiredRoomId(string $clinicId, Procedure $procedure): ?string
    {
        if ($procedure->equipment_id === null) {
            return null;
        }

        return $this->equipment->findForClinic($clinicId, $procedure->equipment_id)?->room_id;
    }
}
