<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\ClinicalPhotoVariant;
use App\Models\ClinicalRecordPhoto;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Gera URLs assinadas de curta duração para as fotos clínicas.
 *
 * Em object storage S3-compatible (Cloudflare R2) usa a URL temporária nativa.
 * Em disco local (dev/testes) cai numa rota assinada servida pela aplicação.
 * O TTL (padrão 1h) vem de config/clinical.php — LGPD: o arquivo nunca é
 * exposto publicamente.
 */
final class ClinicalPhotoUrl
{
    public static function full(ClinicalRecordPhoto $photo): string
    {
        return self::sign($photo, ClinicalPhotoVariant::Full);
    }

    public static function thumbnail(ClinicalRecordPhoto $photo): string
    {
        return self::sign($photo, ClinicalPhotoVariant::Thumb);
    }

    private static function sign(ClinicalRecordPhoto $photo, ClinicalPhotoVariant $variant): string
    {
        $path = $variant->pathOf($photo);
        $disk = Storage::disk($photo->disk);
        $ttl = (int) config('clinical.photo_url_ttl', 60);

        if ($disk->providesTemporaryUrls()) {
            return $disk->temporaryUrl($path, now()->addMinutes($ttl));
        }

        return URL::temporarySignedRoute(
            'clinical.photos.serve',
            now()->addMinutes($ttl),
            ['photo' => $photo->id, 'variant' => $variant],
        );
    }
}
