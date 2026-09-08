<?php

declare(strict_types=1);

namespace App\Http\Requests\Onboarding;

use App\Rules\DeliverableEmailDomain;
use Illuminate\Foundation\Http\FormRequest;

class ResendInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Só o formato é validado. Se o endereço existe, se pertence a um owner e se
     * o cadastro ainda está pendente são perguntas que a resposta não responde.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'email' => ['bail', 'required', 'email', 'max:255', new DeliverableEmailDomain],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'email' => [
                'description' => 'E-mail do owner que pediu um link novo.',
                'example' => 'dono@clinica.com.br',
            ],
        ];
    }
}
