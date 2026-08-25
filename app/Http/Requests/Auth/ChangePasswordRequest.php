<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password as PasswordRule;

class ChangePasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * A senha atual é prova de posse: sem ela, um token vazado trocaria a senha e
     * tomaria a conta. A regra `current_password` confere pelo guard da requisição,
     * então ela vale contra o usuário autenticado, não contra um id do payload.
     *
     * @return array<string, list<string>|array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'current_password:api'],
            'password' => ['required', 'confirmed', 'different:current_password', PasswordRule::defaults()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'current_password.required' => 'A senha atual é obrigatória.',
            'password.required' => 'A nova senha é obrigatória.',
            'password.confirmed' => 'A confirmação não corresponde à nova senha.',
            'password.different' => 'A nova senha precisa ser diferente da atual.',
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'current_password' => [
                'description' => 'Senha em uso, como prova de posse da conta.',
                'example' => 'SenhaAtual@123',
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
