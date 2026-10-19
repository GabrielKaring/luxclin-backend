<?php

declare(strict_types=1);

namespace App\Http\Requests\Onboarding;

use App\Rules\ValidCpf;
use Illuminate\Foundation\Http\FormRequest;

class SetOnboardingProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'cpf' => ['required', 'string', 'max:14', new ValidCpf],
            'phone' => ['required', 'string', 'max:20'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => [
                'description' => 'Nome completo do owner.',
                'example' => 'Ana Ribeiro',
            ],
            'cpf' => [
                'description' => 'CPF do owner, com ou sem máscara.',
                'example' => '529.982.247-25',
            ],
            'phone' => [
                'description' => 'Telefone de contato do owner.',
                'example' => '(11) 98888-7777',
            ],
        ];
    }
}
