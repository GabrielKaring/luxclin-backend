<?php

declare(strict_types=1);

namespace App\Http\Requests\Appointment;

class ShowAppointmentConfirmationRequest extends AppointmentConfirmationRequest
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public function queryParameters(): array
    {
        return self::TOKEN_DOC;
    }
}
