<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Clinic;
use App\Support\Cnpj;
use RuntimeException;

class ClinicTrialException extends RuntimeException
{
    public static function clinicNotFound(string $document): self
    {
        return new self('Nenhuma clínica cadastrada com o CNPJ '.Cnpj::format($document).'.');
    }

    public static function notInTrial(Clinic $clinic): self
    {
        return new self("A clínica {$clinic->name} já está ativa; não há teste a converter.");
    }
}
