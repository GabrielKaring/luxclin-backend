<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Lookups do formulário de agendamento: dado um procedimento, quais
 * profissionais o executam e quais salas são compatíveis com ele.
 */
class AppointmentLookupService
{
    public function __construct(
        private readonly ProcedureRepositoryInterface $procedures,
        private readonly RoomRepositoryInterface $rooms,
        private readonly EquipmentRepositoryInterface $equipment,
    ) {}

    /**
     * @return Collection<int, User>
     *
     * @throws ValidationException
     */
    public function professionalsForProcedure(User $actor, string $procedureId): Collection
    {
        $procedure = $this->findProcedure($actor->clinic_id, $procedureId);

        return $this->procedures->activeProfessionals($procedure);
    }

    /**
     * Salas compatíveis com o procedimento. A compatibilidade é derivada do
     * equipamento exigido: a sala compatível é a que abriga o equipamento.
     * Procedimento sem equipamento (ou equipamento ainda sem sala definida)
     * aceita qualquer sala ativa da clínica.
     *
     * @return Collection<int, Room>
     *
     * @throws ValidationException
     */
    public function roomsForProcedure(User $actor, string $procedureId): Collection
    {
        $clinicId = $actor->clinic_id;
        $procedure = $this->findProcedure($clinicId, $procedureId);

        if ($procedure->equipment_id === null) {
            return $this->rooms->activeForClinic($clinicId);
        }

        $equipment = $this->equipment->findForClinic($clinicId, $procedure->equipment_id);

        if ($equipment?->room_id === null) {
            return $this->rooms->activeForClinic($clinicId);
        }

        $room = $this->rooms->findActiveForClinic($clinicId, $equipment->room_id);

        return $room !== null
            ? new Collection([$room])
            : new Collection;
    }

    /**
     * @throws ValidationException
     */
    private function findProcedure(string $clinicId, string $procedureId): Procedure
    {
        return $this->procedures->findActiveForClinic($clinicId, $procedureId)
            ?? throw ValidationException::withMessages([
                'procedure_id' => ['Procedimento não encontrado ou inativo.'],
            ]);
    }
}
