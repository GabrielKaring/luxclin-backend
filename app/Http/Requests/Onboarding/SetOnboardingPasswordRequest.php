<?php

declare(strict_types=1);

namespace App\Http\Requests\Onboarding;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class SetOnboardingPasswordRequest extends FormRequest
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
            'password' => ['required', 'confirmed', Password::defaults()],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'password' => [
                'description' => 'Senha do owner: mínimo 8 caracteres, com maiúscula, minúscula, número e símbolo.',
                'example' => 'SenhaForte@123',
            ],
            'password_confirmation' => [
                'description' => 'Repetição da senha.',
                'example' => 'SenhaForte@123',
            ],
        ];
    }
}
