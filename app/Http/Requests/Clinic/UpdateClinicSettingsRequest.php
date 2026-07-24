<?php

declare(strict_types=1);

namespace App\Http\Requests\Clinic;

use App\Rules\ClosingAfterOpening;
use App\Rules\HalfHourTime;
use Illuminate\Foundation\Http\FormRequest;

class UpdateClinicSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'timezone' => ['sometimes', 'required', 'timezone'],
            'opening_time' => ['required', 'date_format:H:i', new HalfHourTime],
            'closing_time' => ['required', 'date_format:H:i', new HalfHourTime, new ClosingAfterOpening],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'timezone' => [
                'description' => 'Fuso horário IANA da clínica (ex.: America/Sao_Paulo). Opcional.',
                'example' => 'America/Sao_Paulo',
            ],
            'opening_time' => [
                'description' => 'Horário de abertura no formato H:i, em intervalos de 30 minutos.',
                'example' => '08:00',
            ],
            'closing_time' => [
                'description' => 'Horário de fechamento no formato H:i, posterior à abertura.',
                'example' => '18:00',
            ],
        ];
    }
}
