<?php

declare(strict_types=1);

namespace App\Http\Requests\Portal;

use App\Rules\ClinicExists;
use App\Rules\DeliverableEmailDomain;
use App\Rules\ValidCpf;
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
            'name' => ['required', 'string', 'max:255'],
            'email' => ['bail', 'required', 'email', 'max:255', new DeliverableEmailDomain],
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
                'description' => 'E-mail do cliente. É para ele que vai o link de confirmação, onde a senha é definida.',
                'example' => 'maria.souza@email.com',
            ],
            'cpf' => [
                'description' => 'CPF do cliente (formato 000.000.000-00). Só é conferido na confirmação: com ficha da recepção nesta clínica, ativa, não removida e ainda sem e-mail e sem senha, o cadastro vira um pedido de vínculo que a equipe aprova ou recusa, e a ficha só ganha acesso na aprovação. Com uma ficha removida e outra não removida com o mesmo CPF, vale a não removida; a confirmação é recusada quando a ficha removida é a única com o CPF na clínica.',
                'example' => '529.982.247-25',
            ],
            'phone' => [
                'description' => 'Telefone/WhatsApp do cliente (opcional).',
                'example' => '(48) 99999-9999',
            ],
            'clinic_id' => [
                'description' => 'UUID da clínica, vindo do link de cadastro que a clínica divulga.',
                'example' => '01900000-0000-7000-8000-000000000001',
            ],
        ];
    }
}
