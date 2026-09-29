<?php

declare(strict_types=1);

namespace App\Http\Requests\Professional;

use App\Http\Requests\Professional\Concerns\InteractsWithProfessionalRules;
use Illuminate\Foundation\Http\FormRequest;

class UpdateProfessionalRequest extends FormRequest
{
    use InteractsWithProfessionalRules;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->professionalRules() + [
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return $this->professionalMessages() + [
            'is_active.boolean' => 'O status deve ser verdadeiro ou falso.',
        ];
    }

    public function bodyParameters(): array
    {
        return $this->professionalBodyParameters() + [
            'is_active' => ['description' => 'Status da conta. Omitido mantém o atual. Mudar o status do owner ou o próprio dá 403; desativar manda para revisão os agendamentos futuros pendentes ou confirmados.', 'example' => true],
        ];
    }
}
