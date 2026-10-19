<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Enums\ClientAlertType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreClientAlertRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', 'string', Rule::in(ClientAlertType::values())],
            'description' => ['required', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'type.in' => 'Tipo inválido. Use allergy ou caution.',
            'description.required' => 'Descreva o alerta.',
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'type' => ['description' => 'allergy para contraindicação, caution para ressalva de conduta.', 'example' => 'allergy'],
            'description' => ['description' => 'O que a equipe precisa saber antes de atender.', 'example' => 'Lidocaína tópica'],
        ];
    }
}
