<?php

declare(strict_types=1);

namespace App\Http\Requests\Appointment;

use App\Http\Requests\Appointment\Concerns\InteractsWithAppointmentRules;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Rules\BelongsToClinic;
use Illuminate\Foundation\Http\FormRequest;

class StoreAppointmentRequest extends FormRequest
{
    use InteractsWithAppointmentRules;

    public function rules(): array
    {
        return [
            'client_id' => ['required', 'uuid', new BelongsToClinic(UserRepositoryInterface::class)],
            ...$this->appointmentRules(),
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'client_id' => [
                'description' => 'UUID do cliente/paciente do agendamento.',
                'example' => '01900000-0000-7000-8000-000000000001',
            ],
            ...$this->appointmentBodyParameters(),
        ];
    }
}
