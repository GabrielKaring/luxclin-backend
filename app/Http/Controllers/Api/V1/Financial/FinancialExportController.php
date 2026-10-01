<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Financial;

use App\Http\Controllers\Controller;
use App\Http\Requests\Financial\FinancialReportRequest;
use App\Models\User;
use App\Services\Financial\FinancialExportService;
use Illuminate\Http\Response;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response as ResponseDoc;
use Symfony\Component\HttpFoundation\HeaderUtils;

#[Group('Financeiro', 'Endpoints do módulo financeiro')]
class FinancialExportController extends Controller
{
    public function __construct(
        private readonly FinancialExportService $exportService,
    ) {}

    #[Endpoint('Exportar relatório financeiro', 'Baixa o relatório do período em CSV, com o resumo, o extrato de comissões (na clínica sem comissão, a lista de atendimentos concluídos, sem nenhuma linha de comissão) e o faturamento por dia e por procedimento. Respeita o filtro de profissional e exige a mesma permissão da visão de gestão')]
    #[ResponseDoc(
        content: "Relatório financeiro\r\nCompetência;05/2026\r\nProfissional;Todos\r\n",
        status: 200,
        description: 'text/csv; charset=utf-8, com BOM UTF-8 e ponto e vírgula como separador, entregue como anexo em relatorio-financeiro-AAAA-MM.csv',
    )]
    #[ResponseDoc(
        content: ['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'],
        status: 403,
    )]
    public function export(FinancialReportRequest $request): Response
    {
        /** @var User $actor */
        $actor = $request->user();

        $export = $this->exportService->exportPeriod(
            actor: $actor,
            professionalId: $request->validated('professional_id'),
            period: $request->validated('period'),
        );

        return response($export->contents, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $export->filename,
            ),
        ]);
    }
}
