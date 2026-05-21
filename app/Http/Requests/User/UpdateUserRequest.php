<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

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
            'role' => ['required', 'string', Rule::in(['owner', 'admin', 'professional', 'receptionist'])],
            'is_active' => ['required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'O nome é obrigatório.',
            'role.in' => 'Papel inválido. Use owner, admin, professional ou receptionist.',
            'is_active.required' => 'O status é obrigatório.',
        ];
    }
}
