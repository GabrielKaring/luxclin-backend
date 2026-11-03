<?php

declare(strict_types=1);

namespace App\Enums;

use Illuminate\Database\UniqueConstraintViolationException;

enum ClientUniqueConstraint: string
{
    case Cpf = 'users_clinic_id_cpf_unique';
    case Email = 'users_email_unique';

    private const VIOLATED_NAME = '/violates unique constraint "([^"]+)"/';

    public static function violatedBy(UniqueConstraintViolationException $e): ?self
    {
        $firstLine = strtok((string) ($e->errorInfo[2] ?? ''), "\n");

        return preg_match(self::VIOLATED_NAME, (string) $firstLine, $match) === 1 ? self::tryFrom($match[1]) : null;
    }
}
