<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Financial;

use App\Http\Controllers\Controller;
use App\Http\Requests\Financial\ExportCommissionStatementRequest;
use App\Models\User;
use App\Services\Financial\CommissionStatementService;
use Illuminate\Http\Response;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response as ResponseDoc;
use Symfony\Component\HttpFoundation\HeaderUtils;

#[Group('Financeiro', 'Endpoints do módulo financeiro')]
class CommissionStatementController extends Controller
{
    public function __construct(
        private readonly CommissionStatementService $statementService,
    ) {}

    #[Endpoint('Exportar extrato de comissões em PDF', 'Baixa o extrato de comissões do profissional no período (mês corrente por padrão): cabeçalho com clínica, profissional e competência, uma linha por comissão (data do atendimento no fuso da clínica, procedimento, valor cobrado, comissão combinada, valor creditado e situação) e os totais do período, pago e em aberto. O profissional recebe sempre o próprio extrato')]
    #[ResponseDoc(
        content: '%PDF-1.7',
        status: 200,
        description: 'application/pdf, entregue como anexo em extrato-comissoes-{nome-do-profissional}-AAAA-MM.pdf',
    )]
    #[ResponseDoc(
        content: ['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'],
        status: 403,
        description: 'Papel sem financial.view-own-commissions.',
    )]
    public function __invoke(ExportCommissionStatementRequest $request): Response
    {
        /** @var User $actor */
        $actor = $request->user();

        $export = $this->statementService->export(
            actor: $actor,
            professionalId: $request->validated('professional_id'),
            period: $request->validated('period'),
        );

        return response($export->contents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $export->filename,
            ),
        ]);
    }
}
