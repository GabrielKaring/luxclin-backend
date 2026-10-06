<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Financial;

use App\Enums\ExportFormat;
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
    private const INVALID_DATA = 'Os dados fornecidos são inválidos.';

    public function __construct(
        private readonly CommissionStatementService $statementService,
    ) {}

    #[Endpoint('Exportar extrato de comissões em PDF', 'Baixa o extrato de comissões do profissional no período (mês corrente por padrão): cabeçalho com clínica, profissional e competência, uma linha por comissão (data do atendimento no fuso da clínica, procedimento, valor cobrado, comissão combinada, valor creditado e situação) e os totais do período, pago e em aberto. Quem não tem financial.view-reports recebe sempre o próprio extrato. Recusa com 422 quando a clínica não trabalha com comissão e o mês não tem nenhuma comissão gravada na clínica, quando quem tem financial.view-reports não informa o profissional ou quando o período não tem comissão dele.')]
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
    #[ResponseDoc(
        content: ['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => self::INVALID_DATA, 'details' => ['period' => ['Esta clínica não trabalha com comissão.']]],
        status: 422,
        description: 'Clínica configurada sem comissão e mês sem nenhuma comissão gravada na clínica.',
    )]
    #[ResponseDoc(
        content: ['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => self::INVALID_DATA, 'details' => ['professional_id' => ['Informe o profissional do extrato.']]],
        status: 422,
        description: 'Quem tem financial.view-reports sem professional_id.',
    )]
    #[ResponseDoc(
        content: ['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => self::INVALID_DATA, 'details' => ['period' => ['Não há comissão deste profissional neste período.']]],
        status: 422,
        description: 'Nenhuma comissão do profissional no período, inclusive quando o professional_id não pertence à clínica.',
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
            'Content-Type' => ExportFormat::Pdf->contentType(),
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $export->filename,
            ),
        ]);
    }
}
