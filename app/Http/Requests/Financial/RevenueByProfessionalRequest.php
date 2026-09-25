<?php

declare(strict_types=1);

namespace App\Http\Requests\Financial;

use App\Rules\ValidPeriod;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Sem professional_id: o relatório é a comparação entre os profissionais da
 * clínica, e recortá-lo a um só não tem leitura.
 */
class RevenueByProfessionalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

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
                'description' => 'Período de competência (YYYY-MM). Assume o mês corrente quando ausente.',
                'example' => '2026-05',
            ],
        ];
    }
}
