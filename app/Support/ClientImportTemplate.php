<?php

declare(strict_types=1);

namespace App\Support;

final class ClientImportTemplate
{
    public const EXAMPLE_CPFS = ['90000000175', '90000000256', '90000000337'];

    public static function isExampleCpf(?string $cpf): bool
    {
        return in_array($cpf, self::EXAMPLE_CPFS, true);
    }
}
