<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Controller;
use App\Models\ClientExport;
use App\Services\Client\ClientExportService;
use App\Support\ClientExportUrl;
use Illuminate\Support\Facades\Storage;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Unauthenticated;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[Group('Clientes', 'Cadastro e gestão de clientes/pacientes da clínica')]
class ClientExportFileController extends Controller
{
    public function __construct(
        private readonly ClientExportService $exports,
    ) {}

    #[Endpoint('Baixar exportação da lista de pacientes', 'Entrega o CSV da exportação como anexo pacientes-AAAA-MM-DD.csv. Autorizado apenas pela assinatura da URL, com validade de 15 minutos; não aceita Bearer. Só existe com disco sem URL temporária nativa, como em desenvolvimento')]
    #[Unauthenticated]
    public function __invoke(ClientExport $export): StreamedResponse
    {
        $disk = Storage::disk($export->disk);

        abort_unless($export->path !== null && $disk->exists($export->path), 404);

        return $disk->download($export->path, $this->exports->fileNameOf($export), [
            'Content-Type' => ClientExportUrl::CONTENT_TYPE,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
