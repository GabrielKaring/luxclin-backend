<?php

declare(strict_types=1);

namespace App\Http\Requests\Financial;

/**
 * Mesmos filtros dos relatórios do painel. Quem pode filtrar por quem é regra
 * de negócio e vive no CommissionService: sem financial.view-reports o
 * professional_id é ignorado, não recusado.
 */
class IndexCommissionRequest extends FinancialReportRequest
{
    public function queryParameters(): array
    {
        return [
            'period' => [
                'description' => 'Filtra as comissões pelo período de competência (YYYY-MM).',
                'example' => '2026-05',
            ],
            'professional_id' => [
                'description' => 'Filtra por profissional. Ignorado para quem não tem financial.view-reports, que recebe sempre apenas as próprias comissões.',
                'example' => '01900000-0000-7000-8000-000000000002',
            ],
        ];
    }
}
