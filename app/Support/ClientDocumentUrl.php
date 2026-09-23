<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ClientDocument;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class ClientDocumentUrl
{
    public static function signed(ClientDocument $document): string
    {
        $disk = Storage::disk($document->disk);
        $expiresAt = now()->addMinutes((int) config('clinical.photo_url_ttl', 60));

        if ($disk->providesTemporaryUrls()) {
            return $disk->temporaryUrl($document->path, $expiresAt, [
                'ResponseContentType' => $document->mime_type,
                'ResponseContentDisposition' => self::inlineDisposition($document),
            ]);
        }

        return URL::temporarySignedRoute(
            'clinical.documents.serve',
            $expiresAt,
            ['document' => $document->id],
        );
    }

    public static function fileName(ClientDocument $document): string
    {
        $safe = trim((string) preg_replace('/[^\pL\pN ._()-]+/u', '_', $document->name), ' .');
        $extension = pathinfo($document->path, PATHINFO_EXTENSION);

        if ($safe === '') {
            $safe = 'documento';
        }

        return str_ends_with(mb_strtolower($safe), '.'.$extension) ? $safe : $safe.'.'.$extension;
    }

    public static function inlineDisposition(ClientDocument $document): string
    {
        $name = self::fileName($document);
        $fallback = (string) preg_replace('/[^A-Za-z0-9 ._()-]/', '_', $name);

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $name, $fallback);
    }
}
