<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class ForgotPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Só o formato é validado. Se o endereço existe, se a conta está ativa e se
     * já houve uma solicitação recente são perguntas que a resposta não responde.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:255'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'email' => [
                'description' => 'E-mail da conta que perdeu a senha.',
                'example' => 'recepcao@clinica.com.br',
            ],
        ];
    }
}
