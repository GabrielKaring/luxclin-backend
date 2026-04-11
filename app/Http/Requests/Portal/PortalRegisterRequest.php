<?php

declare(strict_types=1);

namespace App\Http\Requests\Portal;

use Illuminate\Foundation\Http\FormRequest;

class PortalRegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'      => ['required', 'string', 'max:255'],
            'email'     => ['required', 'email', 'max:255', 'unique:users,email'],
            'password'  => ['required', 'string', 'min:8', 'confirmed'],
            'cpf'       => ['required', 'string', 'max:14'],
            'phone'     => ['nullable', 'string', 'max:20'],
            'clinic_id' => ['required', 'uuid', 'exists:clinics,id'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'name' => [
                'description' => 'Nome completo do cliente/paciente.',
                'example'     => 'Maria Souza',
            ],
            'email' => [
                'description' => 'E-mail único do cliente para acesso ao portal.',
                'example'     => 'maria.souza@email.com',
            ],
            'password' => [
                'description' => 'Senha com mínimo de 8 caracteres.',
                'example'     => 'senha@2026',
            ],
            'password_confirmation' => [
                'description' => 'Confirmação da senha.',
                'example'     => 'senha@2026',
            ],
            'cpf' => [
                'description' => 'CPF do cliente (formato 000.000.000-00). Se já houver cadastro com este CPF na clínica, a conta será vinculada.',
                'example'     => '123.456.789-00',
            ],
            'phone' => [
                'description' => 'Telefone/WhatsApp do cliente (opcional).',
                'example'     => '(48) 99999-9999',
            ],
            'clinic_id' => [
                'description' => 'UUID da clínica à qual o cliente pertence.',
                'example'     => '01900000-0000-7000-8000-000000000001',
            ],
        ];
    }
}
