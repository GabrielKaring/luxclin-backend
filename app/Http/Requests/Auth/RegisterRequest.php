<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'                  => ['required', 'string', 'min:2', 'max:255'],
            'email'                 => ['required', 'string', 'email', 'unique:users,email'],
            'password'              => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
            'password_confirmation' => ['required', 'string', 'min:8'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'name' => [
                'description' => 'Nome completo do usuário.',
                'example'     => 'Ana Lima',
            ],
            'email' => [
                'description' => 'E-mail único do usuário.',
                'example'     => 'ana.lima@luxclin.com.br',
            ],
            'password' => [
                'description' => 'Senha com mínimo de 8 caracteres, letras e números.',
                'example'     => 'Senha@2026',
            ],
            'password_confirmation' => [
                'description' => 'Confirmação da senha (deve ser idêntica ao campo password).',
                'example'     => 'Senha@2026',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'O nome é obrigatório.',
            'name.min' => 'O nome deve ter pelo menos 2 caracteres.',
            'email.required' => 'O e-mail é obrigatório.',
            'email.email' => 'Informe um e-mail válido.',
            'email.unique' => 'Este e-mail já está cadastrado.',
            'password.required' => 'A senha é obrigatória.',
            'password.confirmed' => 'As senhas não coincidem.',
            'password_confirmation.required' => 'A confirmação de senha é obrigatória.',
            'password_confirmation.min' => 'A confirmação de senha deve ter pelo menos 8 caracteres.',
        ];
    }
}
