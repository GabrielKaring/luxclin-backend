<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Financial;

use App\Enums\ExportFormat;
use App\Http\Controllers\Controller;
use App\Http\Requests\Financial\ExportFinancialReportRequest;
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

    #[Endpoint('Exportar relatório financeiro', 'Baixa o relatório do período em CSV (padrão) ou PDF, com o resumo, o extrato de comissões (na clínica sem comissão em mês sem nenhuma comissão gravada na clínica, a lista de atendimentos concluídos, sem nenhuma linha de comissão) e o faturamento por dia e por procedimento. O PDF traz o mesmo conteúdo do CSV e só existe para a clínica que não trabalha com comissão. Respeita o filtro de profissional e exige a mesma permissão da visão de gestão')]
    #[ResponseDoc(
        content: "Relatório financeiro\r\nCompetência;05/2026\r\nProfissional;Todos\r\n",
        status: 200,
        description: 'text/csv; charset=utf-8, com BOM UTF-8 e ponto e vírgula como separador, entregue como anexo em relatorio-financeiro-AAAA-MM.csv',
    )]
    #[ResponseDoc(
        content: '%PDF-1.7',
        status: 200,
        description: 'Com format=pdf: application/pdf, entregue como anexo em relatorio-financeiro-AAAA-MM.pdf',
    )]
    #[ResponseDoc(
        content: ['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'],
        status: 403,
    )]
    #[ResponseDoc(
        content: ['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['format' => ['O relatório em PDF está disponível apenas para clínica que não trabalha com comissão.']]],
        status: 422,
        description: 'format=pdf em clínica que trabalha com comissão.',
    )]
    #[ResponseDoc(
        content: ['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['format' => ['O valor do campo format é inválido.']]],
        status: 422,
        description: 'format diferente de csv e pdf.',
    )]
    public function export(ExportFinancialReportRequest $request): Response
    {
        /** @var User $actor */
        $actor = $request->user();

        $format = $request->enum('format', ExportFormat::class) ?? ExportFormat::Csv;

        $export = $this->exportService->exportPeriod(
            actor: $actor,
            professionalId: $request->validated('professional_id'),
            period: $request->validated('period'),
            format: $format,
        );

        return response($export->contents, 200, [
            'Content-Type' => $format->contentType(),
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $export->filename,
            ),
        ]);
    }
}
