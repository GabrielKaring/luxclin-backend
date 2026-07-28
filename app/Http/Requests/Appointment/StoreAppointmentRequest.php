<?php

declare(strict_types=1);

namespace App\Http\Requests\Appointment;

use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Rules\BelongsToClinic;

class StoreAppointmentRequest extends AppointmentRequest
{
    public function rules(): array
    {
        return [
            'client_id' => ['required', 'uuid', new BelongsToClinic(UserRepositoryInterface::class)],
            'professional_id' => ['required', 'uuid', new BelongsToClinic(UserRepositoryInterface::class)],
            'procedure_id' => ['required', 'uuid', new BelongsToClinic(ProcedureRepositoryInterface::class)],
            'room_id' => ['required', 'uuid', new BelongsToClinic(RoomRepositoryInterface::class)],
            'starts_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'client_id' => [
                'description' => 'UUID do cliente/paciente do agendamento.',
                'example' => '01900000-0000-7000-8000-000000000001',
            ],
            'professional_id' => [
                'description' => 'UUID do profissional que realizará o procedimento.',
                'example' => '01900000-0000-7000-8000-000000000002',
            ],
            'procedure_id' => [
                'description' => 'UUID do procedimento (define duração e equipamento necessário).',
                'example' => '01900000-0000-7000-8000-000000000003',
            ],
            'room_id' => [
                'description' => 'UUID da sala onde o atendimento ocorrerá.',
                'example' => '01900000-0000-7000-8000-000000000004',
            ],
            'starts_at' => [
                'description' => 'Início do agendamento (ISO 8601, mínimo 1h de antecedência). Sem offset, vale o fuso da clínica; deve caber no horário de funcionamento.',
                'example' => '2026-07-10T14:00:00',
            ],
            'notes' => [
                'description' => 'Observações do agendamento (opcional, máx. 1000 caracteres).',
                'example' => 'Cliente prefere atendimento à tarde.',
            ],
        ];
    }
}
