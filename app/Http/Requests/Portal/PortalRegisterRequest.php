<?php

declare(strict_types=1);

namespace App\Http\Requests\Portal;

use App\Rules\ClinicExists;
use App\Rules\DeliverableEmailDomain;
use App\Rules\UniqueEmail;
use App\Rules\ValidCpf;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class PortalRegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['bail', 'required', 'email', 'max:255', new UniqueEmail, new DeliverableEmailDomain],
            'password' => ['required', 'confirmed', Password::defaults()],
            'cpf' => ['required', 'string', 'max:14', new ValidCpf],
            'phone' => ['nullable', 'string', 'max:20'],
            'clinic_id' => ['required', 'uuid', new ClinicExists],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'name' => [
                'description' => 'Nome completo do cliente/paciente.',
                'example' => 'Maria Souza',
            ],
            'email' => [
                'description' => 'E-mail único do cliente para acesso ao portal.',
                'example' => 'maria.souza@email.com',
            ],
            'password' => [
                'description' => 'Senha: mínimo 8 caracteres, com maiúscula, minúscula, número e símbolo.',
                'example' => 'Senha@2026',
            ],
            'password_confirmation' => [
                'description' => 'Confirmação da senha.',
                'example' => 'Senha@2026',
            ],
            'cpf' => [
                'description' => 'CPF do cliente (formato 000.000.000-00). Ficha da recepção sem e-mail e sem senha com este CPF na clínica é vinculada.',
                'example' => '529.982.247-25',
            ],
            'phone' => [
                'description' => 'Telefone/WhatsApp do cliente (opcional).',
                'example' => '(48) 99999-9999',
            ],
            'clinic_id' => [
                'description' => 'UUID da clínica à qual o cliente pertence.',
                'example' => '01900000-0000-7000-8000-000000000001',
            ],
        ];
    }
}
