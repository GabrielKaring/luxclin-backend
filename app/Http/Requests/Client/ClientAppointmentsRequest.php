<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Enums\AppointmentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ClientAppointmentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['nullable', 'string', Rule::in(AppointmentStatus::values())],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'status' => [
                'description' => 'Filtra os agendamentos por status (ex.: completed para o prontuário).',
                'example' => AppointmentStatus::Completed->value,
            ],
        ];
    }
}
