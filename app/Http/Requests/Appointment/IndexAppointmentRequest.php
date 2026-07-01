<?php

declare(strict_types=1);

namespace App\Http\Requests\Appointment;

use Illuminate\Foundation\Http\FormRequest;

class IndexAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasAnyRole(['admin', 'owner', 'receptionist']) ?? false;
    }

    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date'],
            'professional_id' => ['nullable', 'uuid'],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'date' => [
                'description' => 'Primeiro dia da agenda consultada (Y-m-d).',
                'example' => '2026-07-10',
            ],
            'to' => [
                'description' => 'Último dia (opcional, para visão semanal). Padrão: igual a date.',
                'example' => '2026-07-16',
            ],
            'professional_id' => [
                'description' => 'Filtra a agenda por profissional (opcional).',
                'example' => '01900000-0000-7000-8000-000000000002',
            ],
        ];
    }
}
