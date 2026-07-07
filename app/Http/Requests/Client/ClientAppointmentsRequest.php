<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Models\Appointment;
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
            'status' => ['nullable', 'string', Rule::in(Appointment::STATUSES)],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'status' => [
                'description' => 'Filtra os agendamentos por status (ex.: completed para o prontuário).',
                'example' => Appointment::STATUS_COMPLETED,
            ],
        ];
    }
}
