<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password as PasswordRule;

class ResetPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * O link não carrega e-mail: o token é opaco e sozinho identifica a conta. Pedir
     * o e-mail aqui só daria a quem tem o token uma forma de descobrir de quem ele é.
     *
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
    public function messages(): array
    {
        return [
            'token.required' => 'O link de redefinição é obrigatório.',
            'token.string' => 'O link de redefinição é inválido.',
            'password.required' => 'A nova senha é obrigatória.',
            'password.confirmed' => 'A confirmação não corresponde à nova senha.',
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'token' => [
                'description' => 'Token recebido no link do e-mail de redefinição.',
                'example' => 'Hn3kQ...',
            ],
            'password' => [
                'description' => 'Nova senha: mínimo 8 caracteres, com maiúscula, minúscula, número e símbolo.',
                'example' => 'SenhaNova@123',
            ],
            'password_confirmation' => [
                'description' => 'Repetição da nova senha.',
                'example' => 'SenhaNova@123',
            ],
        ];
    }
}
