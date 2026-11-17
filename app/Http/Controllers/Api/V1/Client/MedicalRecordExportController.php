<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Client\MedicalRecordExportService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response as ResponseDoc;
use Symfony\Component\HttpFoundation\HeaderUtils;

#[Group('Clientes', 'Cadastro e gestão de clientes/pacientes da clínica')]
class MedicalRecordExportController extends Controller
{
    public function __construct(
        private readonly MedicalRecordExportService $exportService,
    ) {}

    #[Endpoint('Exportar prontuário em PDF', 'Baixa o prontuário do paciente em PDF: cabeçalho da clínica e data de emissão, identificação, resumo de atendimentos, alertas, sessões com prontuário (status e adendos) e anotações. Documentos e fotos não entram. Datas no fuso da clínica. Quem tem patients.view-identity vê o CPF completo e a data de nascimento; os demais veem o CPF parcial e só a idade. Sem medical-records.full-access, só exporta o paciente que o próprio usuário atendeu, mesmo com patients.view; o de outro paciente dá 404')]
    #[ResponseDoc(
        content: '%PDF-1.7',
        status: 200,
        description: 'application/pdf, entregue como anexo em prontuario-AAAA-MM-DD.pdf, com a data de emissão no fuso da clínica e sem o nome do paciente',
    )]
    #[ResponseDoc(
        content: ['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'],
        status: 403,
        description: 'Papel sem medical-records.view.',
    )]
    #[ResponseDoc(
        content: ['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.'],
        status: 404,
        description: 'Paciente de outra clínica, alvo que não é cliente, ou ator sem patients.view nem medical-records.full-access que não atendeu o paciente.',
    )]
    public function __invoke(Request $request, User $client): Response
    {
        /** @var User $actor */
        $actor = $request->user();

        $export = $this->exportService->export($actor, $client);

        return response($export->contents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $export->filename,
            ),
        ]);
    }
}
