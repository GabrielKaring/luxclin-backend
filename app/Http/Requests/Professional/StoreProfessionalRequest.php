<?php

declare(strict_types=1);

namespace App\Http\Requests\Professional;

use App\Enums\ClinicRole;
use App\Http\Requests\Professional\Concerns\InteractsWithProfessionalRules;
use App\Rules\DeliverableEmailDomain;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProfessionalRequest extends FormRequest
{
    use InteractsWithProfessionalRules;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->professionalRules() + [
            'email' => ['bail', 'required', 'string', 'email', 'max:255', new DeliverableEmailDomain],
            'role' => ['nullable', Rule::enum(ClinicRole::class)->except(ClinicRole::Owner)],
        ];
    }

    public function messages(): array
    {
        return $this->professionalMessages() + [
            'email.required' => 'O e-mail é obrigatório.',
            'email.email' => 'Informe um e-mail válido.',
            'role.enum' => 'Selecione um papel válido.',
        ];
    }

    public function bodyParameters(): array
    {
        return $this->professionalBodyParameters() + [
            'email' => ['description' => 'E-mail de acesso, único no sistema; recebe o convite para definir a senha.', 'example' => 'ana@luxclin.app.br'],
        ];
    }

    public function role(): ClinicRole
    {
        return ClinicRole::from($this->validated('role') ?? ClinicRole::Professional->value);
    }
}
