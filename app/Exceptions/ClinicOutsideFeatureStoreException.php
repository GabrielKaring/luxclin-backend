<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;

class ClinicOutsideFeatureStoreException extends Exception
{
    public static function withId(string $clinicId): self
    {
        return new self("Clínica {$clinicId} fora da análise preditiva: o plano não inclui o módulo ou o acesso está bloqueado.");
    }
}
