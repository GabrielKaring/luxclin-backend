<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ClientExport;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class ClientExportUrl
{
    public const CONTENT_TYPE = 'text/csv; charset=utf-8';

    private const TTL_MINUTES = 15;

    public static function signed(ClientExport $export, string $fileName): string
    {
        $disk = Storage::disk($export->disk);
        $expiresAt = now()->addMinutes(self::TTL_MINUTES);

        // O disco local também gera URL temporária, mas ignora os cabeçalhos de resposta pedidos.
        if ($disk instanceof AwsS3V3Adapter) {
            return $disk->temporaryUrl((string) $export->path, $expiresAt, [
                'ResponseContentType' => self::CONTENT_TYPE,
                'ResponseContentDisposition' => self::attachmentDisposition($fileName),
            ]);
        }

        return URL::temporarySignedRoute(
            'clinical.exports.serve',
            $expiresAt,
            ['export' => $export->id],
        );
    }

    private static function attachmentDisposition(string $fileName): string
    {
        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $fileName);
    }
}
