<?php

declare(strict_types=1);

namespace App\Http\Requests\Resource;

use App\Enums\ClinicResourceType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMaintenanceWindowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'maintainable_type' => ['required', 'string', Rule::in(ClinicResourceType::maintainable())],
            'maintainable_id' => ['required', 'uuid'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'maintainable_type.in' => 'Recurso inválido. Use room ou equipment.',
            'maintainable_id.required' => 'Informe o recurso que entra em manutenção.',
            'starts_at.required' => 'Informe o início da manutenção.',
            'ends_at.required' => 'Informe a previsão de retorno.',
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'maintainable_type' => ['description' => 'Tipo do recurso: room ou equipment.', 'example' => 'room'],
            'maintainable_id' => ['description' => 'Id da sala ou do equipamento.', 'example' => '01900000-0000-7000-8000-000000000003'],
            'starts_at' => ['description' => 'Início da parada, no fuso da clínica.', 'example' => '2026-05-25 08:00:00'],
            'ends_at' => ['description' => 'Previsão de retorno, no fuso da clínica.', 'example' => '2026-05-28 18:00:00'],
            'notes' => ['description' => 'Observação sobre a manutenção.', 'example' => 'Troca da lâmpada do laser.'],
        ];
    }
}
