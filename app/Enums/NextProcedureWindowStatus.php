<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Onde a data de corte cai em relação à janela típica em que a coorte faz o próximo procedimento:
 * antes dela, dentro dela ou depois dela.
 */
enum NextProcedureWindowStatus: string
{
    case Upcoming = 'upcoming';

    case Open = 'open';

    case Overdue = 'overdue';
}
