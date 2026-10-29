<?php

declare(strict_types=1);

namespace App\Http\Requests\Appointment;

class ConfirmAppointmentRequest extends AppointmentConfirmationRequest
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return self::TOKEN_DOC;
    }
}
