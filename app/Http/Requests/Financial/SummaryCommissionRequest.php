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
     */
    public function rules(): array
    {
        return [
            'period' => ['nullable', new ValidPeriod],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'period' => [
                'description' => 'Período de competência do resumo (YYYY-MM). Assume o mês corrente quando ausente.',
                'example' => '2026-05',
            ],
        ];
    }
}
