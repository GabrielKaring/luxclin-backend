<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Support\Email;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password as PasswordRule;

class SetPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * O broker resolve o usuário casando a coluna `email` com o valor recebido, sem
     * normalizar. Como a coluna guarda a forma canônica, o valor do link — ou o que a
     * pessoa digitou — precisa chegar canônico aqui, senão a conta não é encontrada.
     */
    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => Email::normalize($email)]);
        }
    }

    /**
     * @return array<string, list<string>|array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::min(8)],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'token' => [
                'description' => 'Token recebido no link do convite.',
                'example' => 'Hn3kQ...',
            ],
            'email' => [
                'description' => 'E-mail do convidado, como veio no link.',
                'example' => 'ana@luxclin.com',
            ],
            'password' => [
                'description' => 'Senha escolhida, com no mínimo 8 caracteres.',
                'example' => 'senhaNova123',
            ],
            'password_confirmation' => [
                'description' => 'Repetição da senha.',
                'example' => 'senhaNova123',
            ],
        ];
    }
}
