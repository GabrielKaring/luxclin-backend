<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Financial;

use App\Http\Controllers\Controller;
use App\Http\Requests\Financial\FinancialReportRequest;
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
}
