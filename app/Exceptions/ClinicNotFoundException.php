<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;

class ClinicNotFoundException extends Exception
{
    public static function withId(string $clinicId): self
    {
        return new self("Clínica {$clinicId} não encontrada.");
    }
}
