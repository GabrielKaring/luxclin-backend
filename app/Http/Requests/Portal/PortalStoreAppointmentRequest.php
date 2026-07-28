<?php

declare(strict_types=1);

namespace App\Http\Requests\Portal;

use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Rules\BelongsToClinic;
use App\Rules\HasRoleInClinic;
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
            'professional_id' => [
                'required',
                'uuid',
                new BelongsToClinic(UserRepositoryInterface::class),
                new HasRoleInClinic('professional', 'owner'),
            ],
            'procedure_id' => ['required', 'uuid', new BelongsToClinic(ProcedureRepositoryInterface::class)],
            'starts_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'professional_id' => [
                'description' => 'UUID do profissional que realizará o procedimento.',
                'example' => '01900000-0000-7000-8000-000000000002',
            ],
            'procedure_id' => [
                'description' => 'UUID do procedimento desejado (deve ter available_online = true).',
                'example' => '01900000-0000-7000-8000-000000000003',
            ],
            'starts_at' => [
                'description' => 'Início do agendamento (ISO 8601, mínimo 1h de antecedência). Sem offset, vale o fuso da clínica; deve caber no horário de funcionamento.',
                'example' => '2026-05-15T14:00:00',
            ],
            'notes' => [
                'description' => 'Observações adicionais do cliente (opcional, máx. 1000 caracteres).',
                'example' => 'Tenho alergia a produtos com parabenos.',
            ],
        ];
    }
}
