<?php

declare(strict_types=1);

namespace App\Http\Requests\Appointment;

use App\Rules\BelongsToClinic;
use Illuminate\Foundation\Http\FormRequest;

class AvailabilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasAnyRole(['admin', 'owner', 'receptionist']) ?? false;
    }

    public function rules(): array
    {
        return [
            'professional_id' => ['required', 'uuid', new BelongsToClinic('users')],
            'procedure_id' => ['required', 'uuid', 'exists:procedures,id'],
            'date' => ['required', 'date_format:Y-m-d'],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'professional_id' => [
                'description' => 'UUID do profissional cuja disponibilidade será consultada.',
                'example' => '01900000-0000-7000-8000-000000000002',
            ],
            'procedure_id' => [
                'description' => 'UUID do procedimento (define duração e equipamento necessário).',
                'example' => '01900000-0000-7000-8000-000000000003',
            ],
            'date' => [
                'description' => 'Dia consultado (formato Y-m-d).',
                'example' => '2026-07-10',
            ],
        ];
    }
}
