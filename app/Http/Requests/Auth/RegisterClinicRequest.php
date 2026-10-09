<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Rules\DeliverableEmailDomain;
use App\Rules\UniqueEmail;
use Illuminate\Foundation\Http\FormRequest;

class RegisterClinicRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'clinic_name' => ['required', 'string', 'max:255'],
            'owner_name' => ['required', 'string', 'max:255'],
            'email' => ['bail', 'required', 'email', 'max:255', new UniqueEmail, new DeliverableEmailDomain],
            'terms_accepted' => ['bail', 'required', 'boolean', 'accepted'],
        ];
    }

    public function messages(): array
    {
        return [
            'email.required' => 'O e-mail é obrigatório.',
            'email.email' => 'Informe um e-mail válido.',
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'clinic_name' => [
                'description' => 'Nome da clínica que será criada na confirmação.',
                'example' => 'Clínica Bela Pele',
            ],
            'owner_name' => [
                'description' => 'Nome completo de quem será o owner da clínica.',
                'example' => 'Maria Souza',
            ],
            'email' => [
                'description' => 'E-mail de quem será o owner. É para ele que vai o link de confirmação.',
                'example' => 'maria.souza@clinicabelapele.com.br',
            ],
            'terms_accepted' => [
                'description' => 'Aceite dos termos de uso e da política de privacidade. A versão aceita é a vigente no backend.',
                'example' => true,
            ],
        ];
    }
}
