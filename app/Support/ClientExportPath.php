<?php

declare(strict_types=1);

namespace App\Support;

final class ClientExportPath
{
    public static function of(string $clinicId, string $exportId): string
    {
        return "clinics/{$clinicId}/exports/clients/{$exportId}.csv";
    }
}
