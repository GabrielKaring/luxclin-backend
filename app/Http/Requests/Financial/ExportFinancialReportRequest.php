<?php

declare(strict_types=1);

namespace App\Http\Requests\Financial;

use App\Enums\ExportFormat;
use Illuminate\Validation\Rule;

class ExportFinancialReportRequest extends FinancialReportRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'format' => ['nullable', Rule::enum(ExportFormat::class)],
        ];
    }

    public function queryParameters(): array
    {
        return [
            ...parent::queryParameters(),
            'format' => [
                'description' => 'Formato do arquivo: `csv` (padrão) ou `pdf`. O PDF só existe para a clínica que não trabalha com comissão.',
                'example' => 'csv',
            ],
        ];
    }
}
