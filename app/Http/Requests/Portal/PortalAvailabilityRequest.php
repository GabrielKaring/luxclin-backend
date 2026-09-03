<?php

declare(strict_types=1);

namespace App\Http\Requests\Portal;

use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Rules\BelongsToClinic;
use Illuminate\Foundation\Http\FormRequest;

class PortalAvailabilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole('client') ?? false;
    }

    public function rules(): array
    {
        return [
            'procedure_id' => ['required', 'uuid', new BelongsToClinic(ProcedureRepositoryInterface::class)],
            'date' => ['required', 'date_format:Y-m-d'],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'procedure_id' => [
                'description' => 'UUID do procedimento desejado (define duração e equipamento necessário).',
                'example' => '01900000-0000-7000-8000-000000000003',
            ],
            'date' => [
                'description' => 'Dia consultado, no fuso da clínica (formato Y-m-d).',
                'example' => '2026-09-10',
            ],
        ];
    }
}
