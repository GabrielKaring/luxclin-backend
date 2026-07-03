<?php

declare(strict_types=1);

namespace App\Http\Requests\Appointment;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Base das requests do módulo de Agendamentos: centraliza a autorização por
 * papel (recepção/admin) compartilhada por todas as ações.
 */
abstract class AppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasAnyRole(['admin', 'owner', 'receptionist']) ?? false;
    }
}
