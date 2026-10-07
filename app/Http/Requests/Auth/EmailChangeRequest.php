<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Rules\DeliverableEmailDomain;
use App\Support\Email;
use Illuminate\Foundation\Http\FormRequest;

class EmailChangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Sem `UniqueEmail`: dizer que o endereço já é de outra conta revelaria quem tem conta.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'email' => ['bail', 'required', 'string', 'email', 'max:255', new DeliverableEmailDomain],
            'current_password' => ['required', 'string', 'current_password:api'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'O novo e-mail é obrigatório.',
            'email.email' => 'Informe um e-mail válido.',
            'current_password.required' => 'A senha atual é obrigatória.',
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'email' => [
                'description' => 'Endereço que passa a ser o e-mail da conta depois da confirmação.',
                'example' => 'novo@clinica.com.br',
            ],
            'current_password' => [
                'description' => 'Senha em uso, como prova de posse da conta.',
                'example' => 'SenhaAtual@123',
            ],
        ];
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => Email::normalize($email)]);
        }
    }
}
