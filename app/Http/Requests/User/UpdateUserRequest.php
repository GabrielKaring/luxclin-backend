<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use App\Enums\ClinicRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'role' => ['required', 'string', Rule::enum(ClinicRole::class)],
            'is_active' => ['required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'O nome é obrigatório.',
            'role.enum' => 'Papel inválido. Use owner, admin, professional ou receptionist.',
            'is_active.required' => 'O status é obrigatório.',
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'Nome completo do usuário.', 'example' => 'Ana Lima'],
            'role' => ['description' => 'Papel: owner, admin, professional ou receptionist.', 'example' => 'professional'],
            'is_active' => ['description' => 'Status do usuário (true = ativo, false = inativo).', 'example' => true],
        ];
    }
}
