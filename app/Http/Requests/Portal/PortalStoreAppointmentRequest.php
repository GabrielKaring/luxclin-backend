<?php

declare(strict_types=1);

namespace App\Http\Requests\Portal;

use Illuminate\Foundation\Http\FormRequest;

class PortalStoreAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole('client') ?? false;
    }

    public function rules(): array
    {
        return [
            'professional_id' => ['required', 'uuid', 'exists:users,id'],
            'procedure_id'    => ['required', 'uuid', 'exists:procedures,id'],
            'starts_at'       => ['required', 'date', 'after:now'],
            'notes'           => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'professional_id' => [
                'description' => 'UUID do profissional que realizará o procedimento.',
                'example'     => '01900000-0000-7000-8000-000000000002',
            ],
            'procedure_id' => [
                'description' => 'UUID do procedimento desejado (deve ter available_online = true).',
                'example'     => '01900000-0000-7000-8000-000000000003',
            ],
            'starts_at' => [
                'description' => 'Data e hora de início do agendamento (ISO 8601, deve ser futura).',
                'example'     => '2026-05-15T14:00:00',
            ],
            'notes' => [
                'description' => 'Observações adicionais do cliente (opcional, máx. 1000 caracteres).',
                'example'     => 'Tenho alergia a produtos com parabenos.',
            ],
        ];
    }
}
