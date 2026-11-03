<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class SignedCsvUrl
{
    public const CONTENT_TYPE = 'text/csv; charset=utf-8';

    private const TTL_MINUTES = 15;

    /**
     * @param  array<string, string>  $routeParameters
     */
    public static function to(string $disk, string $path, string $fileName, string $route, array $routeParameters): string
    {
        $storage = Storage::disk($disk);
        $expiresAt = now()->addMinutes(self::TTL_MINUTES);

        // O disco local também gera URL temporária, mas ignora os cabeçalhos de resposta pedidos.
        if ($storage instanceof AwsS3V3Adapter) {
            return $storage->temporaryUrl($path, $expiresAt, [
                'ResponseContentType' => self::CONTENT_TYPE,
                'ResponseContentDisposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $fileName),
            ]);
        }

        return URL::temporarySignedRoute($route, $expiresAt, $routeParameters);
    }
}
