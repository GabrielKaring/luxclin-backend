<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Os recursos que um agendamento reserva e que podem ser desativados sem que os
 * compromissos já marcados sumam junto.
 */
enum ClinicResourceType: string
{
    case Room = 'room';
    case Equipment = 'equipment';
    case Procedure = 'procedure';
}
