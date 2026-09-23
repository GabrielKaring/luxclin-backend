<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Controller;
use App\Models\ClientDocument;
use App\Support\ClientDocumentUrl;
use Illuminate\Support\Facades\Storage;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Unauthenticated;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[Group('Documentos do paciente', 'Termos, exames e receitas anexados à ficha do paciente')]
class ClientDocumentFileController extends Controller
{
    #[Endpoint('Servir documento do paciente', 'Entrega o binário do documento. Autorizado apenas pela assinatura da URL, com TTL curto; não aceita Bearer e não lista nada.')]
    #[Unauthenticated]
    public function __invoke(ClientDocument $document): StreamedResponse
    {
        $disk = Storage::disk($document->disk);

        abort_unless($disk->exists($document->path), 404);

        return $disk->response($document->path, null, [
            'Content-Type' => $document->mime_type,
            'Content-Disposition' => ClientDocumentUrl::inlineDisposition($document),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
