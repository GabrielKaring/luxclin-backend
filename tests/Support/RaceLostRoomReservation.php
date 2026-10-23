<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\ResourceConflictKind;
use App\Exceptions\ResourceConflictException;
use App\Models\Appointment;
use App\Services\Appointment\AppointmentPlan;
use App\Services\Appointment\AppointmentResourceReservation;

/**
 * Recusa toda reserva com o conflito de sala que a constraint de sobreposição devolve, sem o recurso.
 * Não reproduz a corrida em si: a sala nunca chega a ser ocupada, então a leitura posterior do ocupante
 * não acha ninguém, como quando a outra transação desfaz a reserva antes dessa leitura.
 */
final class RaceLostRoomReservation extends AppointmentResourceReservation
{
    public function reserve(
        string $professionalId,
        array $roomIds,
        AppointmentPlan $plan,
        ?string $ignoreId,
        callable $persist,
    ): Appointment {
        throw new ResourceConflictException('A sala já está ocupada nesse horário.', ResourceConflictKind::Room);
    }
}
