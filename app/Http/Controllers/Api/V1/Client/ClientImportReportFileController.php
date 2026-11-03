<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Controller;
use App\Models\ClientImport;
use App\Services\Client\ClientImportReport;
use App\Support\ClientImportPath;
use App\Support\SignedCsvUrl;
use Illuminate\Support\Facades\Storage;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Unauthenticated;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[Group('Clientes', 'Cadastro e gestão de clientes/pacientes da clínica')]
class ClientImportReportFileController extends Controller
{
    public function __construct(
        private readonly ClientImportReport $report,
    ) {}

    #[Endpoint('Baixar relatório das linhas recusadas da importação', 'Entrega o CSV das linhas recusadas, com o cabeçalho original e a coluna Motivo, como anexo pacientes-recusados-AAAA-MM-DD.csv. Autorizado apenas pela assinatura da URL, com validade de 15 minutos; não aceita Bearer. Usada quando o disco não é S3, como em desenvolvimento')]
    #[Unauthenticated]
    public function __invoke(ClientImport $import): StreamedResponse
    {
        $disk = Storage::disk($import->disk);
        $path = ClientImportPath::report($import->clinic_id, $import->id);

        abort_unless($disk->exists($path), 404);

        return $disk->download($path, $this->report->fileNameOf($import), [
            'Content-Type' => SignedCsvUrl::CONTENT_TYPE,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
