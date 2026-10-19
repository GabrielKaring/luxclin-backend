<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Recorte temporal do histórico do cliente no portal. É só sobre quando o
 * atendimento acontece — status é eixo separado, e os dois se combinam.
 */
enum ClientAppointmentScope: string
{
    case Upcoming = 'upcoming';

    case Past = 'past';
}
