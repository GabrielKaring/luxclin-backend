<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use App\Enums\ClinicRole;
use App\Http\Requests\Professional\Concerns\InteractsWithProfessionalRules;
use App\Rules\DeliverableEmailDomain;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class CreateUserRequest extends FormRequest
{
    use InteractsWithProfessionalRules;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'email' => ['bail', 'required', 'string', 'email', 'max:255', new DeliverableEmailDomain],
            'role' => ['required', 'string', Rule::enum(ClinicRole::class)],
            'is_professional' => ['exclude_unless:role,owner', 'boolean'],
            ...$this->profileRules(),
        ];
    }

    public function invitesProfessional(): bool
    {
        $role = $this->input('role');

        return $role === ClinicRole::Professional->value
            || ($role === ClinicRole::Owner->value && $this->boolean('is_professional'));
    }

    public function messages(): array
    {
        return [
            'name.required' => 'O nome é obrigatório.',
            'name.min' => 'O nome deve ter pelo menos 2 caracteres.',
            'email.required' => 'O e-mail é obrigatório.',
            'email.email' => 'Informe um e-mail válido.',
            'role.required' => 'O papel é obrigatório.',
            'role.enum' => 'Papel inválido. Use owner, admin, professional ou receptionist.',
            ...Arr::except($this->professionalMessages(), ['name.required', 'name.min', 'name.max']),
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'Nome completo do usuário.', 'example' => 'Ana Lima'],
            'email' => ['description' => 'E-mail do usuário (único no sistema).', 'example' => 'ana@luxclin.app.br'],
            'role' => ['description' => 'Papel: owner, admin, professional ou receptionist.', 'example' => 'professional'],
            'is_professional' => ['description' => 'Só com role owner: verdadeiro cria também o perfil profissional e exige job_title. Ignorado nos outros papéis.', 'example' => false],
            ...Arr::except($this->professionalBodyParameters(), ['name', 'job_title']),
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function profileRules(): array
    {
        $unlessInvitingProfessional = Rule::excludeIf(fn (): bool => ! $this->invitesProfessional());

        return array_map(
            fn (array $rules): array => [$unlessInvitingProfessional, ...$rules],
            Arr::except($this->professionalRules(), 'name'),
        );
    }
}
