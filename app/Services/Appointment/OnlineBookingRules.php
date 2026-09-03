<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\Models\Procedure;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use Illuminate\Validation\ValidationException;

/**
 * O que o cliente pode agendar sozinho pelo portal.
 *
 * Fonte única do agendamento online — a consulta de disponibilidade e a criação
 * recusam pelo mesmo critério, senão a vitrine oferece horário de procedimento
 * que a criação vai rejeitar. As duas recusas são distintas de propósito:
 * inativo e fora do agendamento online têm causas diferentes, e a mensagem
 * precisa dizer qual é.
 */
class OnlineBookingRules
{
    public function __construct(
        private readonly ProcedureRepositoryInterface $procedures,
    ) {}

    /**
     * @throws ValidationException
     */
    public function resolveProcedure(string $clinicId, string $procedureId): Procedure
    {
        $procedure = $this->procedures->findActiveForClinic($clinicId, $procedureId)
            ?? throw ValidationException::withMessages([
                'procedure_id' => ['Procedimento não encontrado ou inativo.'],
            ]);

        if (! $procedure->available_online) {
            throw ValidationException::withMessages([
                'procedure_id' => ['Este procedimento não está disponível para agendamento online.'],
            ]);
        }

        return $procedure;
    }
}
