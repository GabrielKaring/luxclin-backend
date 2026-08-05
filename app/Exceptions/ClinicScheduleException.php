<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/
class ClinicScheduleException extends RuntimeException
{
    public static function missingDayForDate(string $date): self
    {
        return new self("Clínica sem grade de funcionamento para o dia solicitado: {$date}.");
    }

    public static function missingWindow(string $clinicId, string $field): self
    {
        return new self("Dia atendido sem {$field} definido na grade da clínica: {$clinicId}.");
    }

    public static function missingDayRow(string $clinicId, int $weekday): self
    {
        return new self("Clínica sem a linha do dia {$weekday} na grade semanal: {$clinicId}.");
    }

    public static function incompleteWeek(string $clinicId): self
    {
        return new self("Grade semanal incompleta na clínica: {$clinicId}.");
    }
}
