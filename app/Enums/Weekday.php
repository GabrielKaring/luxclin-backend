<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Dia da semana da grade de funcionamento.
 *
 * O valor é inteiro e alinhado com `Carbon::dayOfWeek` — domingo é 0 —, porque
 * é assim que o payload da configuração trafega e que o dia é lido do instante
 * do agendamento. A ordem dos cases é a ordem da semana, e é ela que a
 * semeadura percorre.
 */
enum Weekday: int
{
    case Sunday = 0;
    case Monday = 1;
    case Tuesday = 2;
    case Wednesday = 3;
    case Thursday = 4;
    case Friday = 5;
    case Saturday = 6;
}
