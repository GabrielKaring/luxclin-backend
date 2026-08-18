<?php

declare(strict_types=1);

namespace App\Http\Requests\Financial;

use App\Rules\ValidPeriod;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Filtros comuns ao painel financeiro inteiro — extrato, resumo e gráficos. As
 * subclasses só especializam a descrição da doc. O `professional_id` é
 * validado apenas quanto ao formato: profissional de outra clínica devolve
 * resultado vazio pelo isolamento de tenant — não 422.
 */
class FinancialReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'period' => ['nullable', new ValidPeriod],
            'professional_id' => ['nullable', 'uuid'],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'period' => [
                'description' => 'Período de competência (YYYY-MM). Assume o mês corrente quando ausente.',
                'example' => '2026-05',
            ],
            'professional_id' => [
                'description' => 'Restringe o relatório a um profissional. Ausente, descreve a clínica toda.',
                'example' => '01900000-0000-7000-8000-000000000002',
            ],
        ];
    }
}
