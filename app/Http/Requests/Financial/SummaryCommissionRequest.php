<?php

declare(strict_types=1);

namespace App\Http\Requests\Financial;

/**
 * O resumo filtra pelos mesmos parâmetros dos demais relatórios do painel;
 * só a descrição da doc é própria, porque aqui o filtro recorta o resumo
 * inteiro — faturamento bruto incluído.
 */
class SummaryCommissionRequest extends FinancialReportRequest
{
    public function queryParameters(): array
    {
        return [
            'period' => [
                'description' => 'Período de competência do resumo (YYYY-MM). Assume o mês corrente quando ausente.',
                'example' => '2026-05',
            ],
            'professional_id' => [
                'description' => 'Restringe o resumo inteiro a um profissional. Ausente, o resumo é o da clínica toda.',
                'example' => '01900000-0000-7000-8000-000000000002',
            ],
        ];
    }
}
