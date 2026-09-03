<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Clinical;

use App\Http\Controllers\Controller;
use App\Models\ClinicalRecordPhoto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Unauthenticated;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serve fotos clínicas a partir de disco que não gera URLs temporárias nativas
 * (dev/testes com disco local). O acesso é autorizado exclusivamente pela
 * assinatura da URL (middleware `signed`) — nunca há listagem pública.
 *
 * Em produção (Cloudflare R2) este endpoint não é usado: a URL assinada aponta
 * diretamente para o object storage.
 */
#[Group('Prontuário', 'Registro da evolução clínica do paciente')]
class ClinicalPhotoController extends Controller
{
    #[Endpoint('Servir foto clínica', 'Entrega o binário da foto (original ou thumbnail). Autorizado apenas pela assinatura da URL, com TTL curto — não aceita Bearer e não lista nada.')]
    #[Unauthenticated]
    public function __invoke(Request $request, ClinicalRecordPhoto $photo, string $variant): StreamedResponse
    {
        $path = $variant === 'thumb'
            ? ($photo->thumbnail_path ?? $photo->path)
            : $photo->path;

        $disk = Storage::disk($photo->disk);

        abort_unless($disk->exists($path), 404);

        return $disk->response($path);
    }
}
