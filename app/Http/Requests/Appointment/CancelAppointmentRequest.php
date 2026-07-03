<?php

declare(strict_types=1);

namespace App\Http\Requests\Appointment;

class CancelAppointmentRequest extends AppointmentRequest
{
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'reason' => [
                'description' => 'Motivo do cancelamento (obrigatório).',
                'example' => 'Cliente solicitou remarcação.',
            ],
        ];
    }
}
