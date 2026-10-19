<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Financial;

use App\Http\Controllers\Controller;
use App\Http\Requests\Financial\FinancialReportRequest;
use App\Http\Requests\Financial\RevenueByProfessionalRequest;
use App\Services\Financial\FinancialReportService;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Financeiro', 'Endpoints do módulo financeiro')]
class FinancialReportController extends Controller
{
    public function __construct(
        private readonly FinancialReportService $reportService,
    ) {}

    #[Endpoint('Faturamento diário', 'Faturamento por dia do período, com um item por dia do mês: dia sem atendimento concluído vem com valor zero')]
    #[Response(['data' => [['date' => '2026-05-01', 'revenue' => 0.0]]], status: 200)]
    public function revenueDaily(FinancialReportRequest $request): JsonResponse
    {
        $revenue = $this->reportService->getDailyRevenue(
            clinicId: $request->user()->clinic_id,
            period: $request->validated('period'),
            professionalId: $request->validated('professional_id'),
        );

        return response()->json(['data' => $revenue]);
    }

    #[Endpoint('Faturamento por procedimento', 'Faturamento agrupado por procedimento no período, com nome, valor e quantidade de atendimentos, do maior valor para o menor. category é a categoria atual do procedimento (nula quando ele não tem). is_deleted marca o procedimento já excluído do catálogo, que continua no relatório para o total fechar com o faturamento bruto')]
    #[Response(['data' => [['procedure_id' => '01900000-0000-7000-8000-000000000003', 'name' => 'Limpeza de pele', 'category' => 'facial', 'is_deleted' => false, 'revenue' => 1200.0, 'appointments_count' => 4]]], status: 200)]
    public function revenueByProcedure(FinancialReportRequest $request): JsonResponse
    {
        $revenue = $this->reportService->getRevenueByProcedure(
            clinicId: $request->user()->clinic_id,
            period: $request->validated('period'),
            professionalId: $request->validated('professional_id'),
        );

        return response()->json(['data' => $revenue]);
    }

    #[Endpoint('Receita e repasse por profissional', 'Receita dos atendimentos concluídos no período agrupada por profissional, da maior receita para a menor (empate pelo nome). sessions conta os atendimentos concluídos; commissions é a soma das comissões do período e vem nula em todos os itens quando a clínica não trabalha com comissão e o mês não tem nenhuma comissão gravada na clínica. Profissional sem atendimento concluído no mês não aparece; is_deleted marca o profissional já excluído, que continua no relatório para o total fechar com o faturamento bruto')]
    #[Response(['data' => [['professional_id' => '01900000-0000-7000-8000-000000000002', 'name' => 'Ana Souza', 'is_deleted' => false, 'sessions' => 12, 'gross_revenue' => 3650.5, 'commissions' => 365.05]]], status: 200)]
    public function revenueByProfessional(RevenueByProfessionalRequest $request): JsonResponse
    {
        $revenue = $this->reportService->getRevenueByProfessional(
            clinicId: $request->user()->clinic_id,
            period: $request->validated('period'),
        );

        return response()->json(['data' => $revenue]);
    }
}
