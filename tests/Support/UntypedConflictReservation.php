<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Exceptions\ResourceConflictException;
use App\Models\Appointment;
use App\Services\Appointment\AppointmentPlan;
use App\Services\Appointment\AppointmentResourceReservation;

/**
 * Recusa toda reserva com um conflito sem tipo, que a reserva real não produz: existe só para observar
 * como a agenda reage a esse contrato quebrado.
 */
final class UntypedConflictReservation extends AppointmentResourceReservation
{
    public function reserve(
        string $professionalId,
        array $roomIds,
        AppointmentPlan $plan,
        ?string $ignoreId,
        callable $persist,
    ): Appointment {
        throw new ResourceConflictException;
    }
}
