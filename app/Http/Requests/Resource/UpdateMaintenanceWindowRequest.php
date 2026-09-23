<?php

declare(strict_types=1);

namespace App\Http\Requests\Resource;

use Illuminate\Foundation\Http\FormRequest;

class UpdateMaintenanceWindowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'starts_at.required' => 'Informe o início da manutenção.',
            'ends_at.required' => 'Informe a previsão de retorno.',
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'starts_at' => ['description' => 'Início da parada, no fuso da clínica.', 'example' => '2026-05-25 08:00:00'],
            'ends_at' => ['description' => 'Previsão de retorno, no fuso da clínica.', 'example' => '2026-05-28 18:00:00'],
            'notes' => ['description' => 'Observação sobre a manutenção.', 'example' => 'Troca da lâmpada do laser.'],
        ];
    }
}
