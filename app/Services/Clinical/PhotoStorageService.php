<?php

declare(strict_types=1);

namespace App\Services\Clinical;

use App\Enums\ClinicalRecordPhotoType;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordPhoto;
use App\Repositories\Contracts\ClinicalRecordRepositoryInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Persiste as fotos clínicas no object storage (S3-compatible / Cloudflare R2).
 *
 * O arquivo é gravado num bucket PRIVADO; a leitura acontece apenas por URL
 * assinada (ver App\Support\ClinicalPhotoUrl). Um thumbnail 200x200 é gerado
 * no momento do upload e guardado como variante separada.
 */
class PhotoStorageService
{
    private const MIME_PNG = 'image/png';

    private const MIME_JPEG = 'image/jpeg';

    public function __construct(
        private readonly ClinicalRecordRepositoryInterface $records,
    ) {}

    public function store(ClinicalRecord $record, UploadedFile $file, ClinicalRecordPhotoType $type): ClinicalRecordPhoto
    {
        $disk = $this->disk();
        $directory = $this->directory($record);
        $extension = $this->safeExtension($file);

        $path = $file->storeAs($directory, Str::uuid()->toString().'.'.$extension, ['disk' => $disk]);
        $thumbnailPath = $this->makeThumbnail($disk, $directory, $file, $extension);

        try {
            return $this->records->addPhoto([
                'clinic_id' => $record->clinic_id,
                'clinical_record_id' => $record->id,
                'type' => $type,
                'disk' => $disk,
                'path' => $path,
                'thumbnail_path' => $thumbnailPath,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $this->safeMime($file),
                'size' => $file->getSize(),
            ]);
        } catch (\Throwable $e) {
            // Evita órfãos no bucket caso a gravação no banco falhe.
            Storage::disk($disk)->delete(array_filter([$path, $thumbnailPath]));

            throw $e;
        }
    }

    private function disk(): string
    {
        return (string) config('clinical.disk', 'clinical');
    }

    private function directory(ClinicalRecord $record): string
    {
        return "clinics/{$record->clinic_id}/clients/{$record->client_id}/photos/{$record->id}";
    }

    private function safeExtension(UploadedFile $file): string
    {
        return $this->safeMime($file) === self::MIME_PNG ? 'png' : 'jpg';
    }

    private function safeMime(UploadedFile $file): string
    {
        return $file->getMimeType() === self::MIME_PNG ? self::MIME_PNG : self::MIME_JPEG;
    }

    /**
     * Miniatura 200x200; sem redimensionamento, copia o original; falhando a gravação, devolve null.
     */
    private function makeThumbnail(string $disk, string $directory, UploadedFile $file, string $extension): ?string
    {
        try {
            $binary = $this->resizeToThumbnail($file);

            // O redimensionamento sempre produz JPEG; alinhamos extensão e
            // ContentType ao conteúdo real. Sem GD, degrada copiando o original.
            if ($binary !== null) {
                $thumbnailPath = $directory.'/thumb_'.Str::uuid()->toString().'.jpg';
                $contentType = self::MIME_JPEG;
            } else {
                $thumbnailPath = $directory.'/thumb_'.Str::uuid()->toString().'.'.$extension;
                $binary = (string) file_get_contents($file->getRealPath());
                $contentType = $this->safeMime($file);
            }

            Storage::disk($disk)->put($thumbnailPath, $binary, ['ContentType' => $contentType]);

            return $thumbnailPath;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Redimensiona a imagem para caber num quadrado de `thumbnail_size` px
     * usando a extensão GD. Retorna null quando GD não está disponível.
     */
    private function resizeToThumbnail(UploadedFile $file): ?string
    {
        if (! \function_exists('imagecreatefromstring')) {
            return null;
        }

        $source = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));

        if ($source === false) {
            return null;
        }

        $size = (int) config('clinical.thumbnail_size', 200);
        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min($size / $width, $size / $height, 1);
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        $thumbnail = imagecreatetruecolor($targetWidth, $targetHeight);
        imagecopyresampled($thumbnail, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        ob_start();
        imagejpeg($thumbnail, null, 80);
        $binary = (string) ob_get_clean();

        imagedestroy($source);
        imagedestroy($thumbnail);

        return $binary;
    }
}
