<?php

declare(strict_types=1);

namespace App\Http\Requests\Professional;

use Illuminate\Foundation\Http\FormRequest;

class ProfessionalAbsenceRequest extends FormRequest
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
            'reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'starts_at.required' => 'Informe o início da ausência.',
            'starts_at.date' => 'Informe uma data válida para o início da ausência.',
            'ends_at.required' => 'Informe o fim da ausência.',
            'ends_at.date' => 'Informe uma data válida para o fim da ausência.',
            'reason.max' => 'O motivo pode ter no máximo 255 caracteres.',
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'starts_at' => ['description' => 'Início da ausência, no fuso da clínica.', 'example' => '2026-10-05 00:00:00'],
            'ends_at' => ['description' => 'Fim da ausência, no fuso da clínica; precisa ser depois do início e ainda não ter passado.', 'example' => '2026-10-10 00:00:00'],
            'reason' => ['description' => 'Motivo da ausência.', 'example' => 'Férias'],
        ];
    }
}
