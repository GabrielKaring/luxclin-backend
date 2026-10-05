<?php

declare(strict_types=1);

namespace App\Http\Requests\Financial;

class ExportCommissionStatementRequest extends FinancialReportRequest
{
    public function queryParameters(): array
    {
        return [
            'period' => [
                'description' => 'Período de competência do extrato (YYYY-MM). Assume o mês corrente quando ausente.',
                'example' => '2026-05',
            ],
            'professional_id' => [
                'description' => 'Profissional do extrato. Ignorado para quem não tem financial.view-reports, que recebe sempre o próprio extrato.',
                'example' => '01900000-0000-7000-8000-000000000002',
            ],
        ];
    }
}
