<?php

declare(strict_types=1);

namespace App\Http\Requests\Portal;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password as PasswordRule;

class PortalRegisterConfirmRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>|array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string'],
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'token' => 'link de confirmação',
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'token' => [
                'description' => 'Token do link de confirmação enviado por e-mail, com 64 caracteres.',
                'example' => 'Hn3kQ...',
            ],
            'password' => [
                'description' => 'Senha escolhida: mínimo 8 caracteres, com maiúscula, minúscula, número e símbolo.',
                'example' => 'SenhaNova@123',
            ],
            'password_confirmation' => [
                'description' => 'Repetição da senha.',
                'example' => 'SenhaNova@123',
            ],
        ];
    }
}
