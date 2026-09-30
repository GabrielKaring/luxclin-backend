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
        $profileRules = $this->carriesOnlyActivation() ? [] : $this->professionalRules();

        return $profileRules + [
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function carriesOnlyActivation(): bool
    {
        return $this->getInputSource()->keys() === ['is_active'];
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
            'is_active' => ['description' => 'Status da conta. Omitido mantém o atual. Um corpo só com is_active muda apenas o status e preserva nome, função, registro e vínculos com procedimentos; com qualquer outro campo junto, a edição substitui todos os dados. Mudar o status do owner ou o próprio dá 403; desativar manda para revisão os agendamentos futuros pendentes ou confirmados.', 'example' => true],
        ];
    }
}
