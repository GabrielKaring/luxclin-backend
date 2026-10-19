<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use App\Rules\DeliverableEmailDomain;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'email' => ['bail', 'required', 'string', 'email', 'max:255', new DeliverableEmailDomain],
            'role' => ['required', 'string', Rule::in(['owner', 'admin', 'professional', 'receptionist'])],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'O nome é obrigatório.',
            'name.min' => 'O nome deve ter pelo menos 2 caracteres.',
            'email.required' => 'O e-mail é obrigatório.',
            'email.email' => 'Informe um e-mail válido.',
            'role.required' => 'O papel é obrigatório.',
            'role.in' => 'Papel inválido. Use owner, admin, professional ou receptionist.',
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'Nome completo do usuário.', 'example' => 'Ana Lima'],
            'email' => ['description' => 'E-mail do usuário (único no sistema).', 'example' => 'ana@luxclin.app.br'],
            'role' => ['description' => 'Papel: owner, admin, professional ou receptionist.', 'example' => 'professional'],
        ];
    }
}
