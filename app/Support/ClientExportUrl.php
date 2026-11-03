<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ClientExport;

final class ClientExportUrl
{
    public static function signed(ClientExport $export, string $fileName): string
    {
        return SignedCsvUrl::to($export->disk, (string) $export->path, $fileName, 'clinical.exports.serve', ['export' => $export->id]);
    }
}
