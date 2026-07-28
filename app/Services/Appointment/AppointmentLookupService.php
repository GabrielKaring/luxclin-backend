<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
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
        private readonly ProcedureRoomCompatibility $roomCompatibility,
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
     * Salas compatíveis com o procedimento.
     *
     * @return Collection<int, Room>
     *
     * @throws ValidationException
     */
    public function roomsForProcedure(User $actor, string $procedureId): Collection
    {
        $clinicId = $actor->clinic_id;

        return $this->roomCompatibility->compatibleRooms(
            $clinicId,
            $this->findProcedure($clinicId, $procedureId),
        );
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
