<?php

declare(strict_types=1);

namespace App\Http\Requests\Financial;

use App\Rules\ValidPeriod;
use Illuminate\Foundation\Http\FormRequest;

class SummaryCommissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Mesmo contrato de período do extrato e do fechamento: ausente cai no mês
     * corrente, fora do formato é 422 — e não um resumo zerado.
     *
     * O `professional_id` também segue o extrato: validado só quanto ao
     * formato, porque profissional de outra clínica devolve resumo zerado pelo
     * isolamento de tenant — não 422.
     */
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
