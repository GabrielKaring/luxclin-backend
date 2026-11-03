<?php

declare(strict_types=1);

namespace App\Support;

final class ClientImportPath
{
    public static function source(string $clinicId, string $importId): string
    {
        return self::directory($clinicId, $importId).'/source.csv';
    }

    public static function report(string $clinicId, string $importId): string
    {
        return self::directory($clinicId, $importId).'/report.csv';
    }

    private static function directory(string $clinicId, string $importId): string
    {
        return "clinics/{$clinicId}/imports/clients/{$importId}";
    }
}
