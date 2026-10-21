<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use App\Enums\ClinicRole;
use App\Http\Requests\Professional\Concerns\InteractsWithProfessionalRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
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
            'role' => ['required', 'string', Rule::enum(ClinicRole::class)],
            'is_active' => ['required', 'boolean'],
            'is_professional' => ['exclude_unless:role,owner', 'boolean'],
            ...$this->profileRules(),
        ];
    }

    public function assignsAttendingRole(): bool
    {
        $role = $this->input('role');

        return $role === ClinicRole::Professional->value
            || ($role === ClinicRole::Owner->value && $this->boolean('is_professional'));
    }

    public function messages(): array
    {
        return [
            'name.required' => 'O nome é obrigatório.',
            'role.enum' => 'Papel inválido. Use owner, admin, professional ou receptionist.',
            'is_active.required' => 'O status é obrigatório.',
            ...Arr::except($this->professionalMessages(), ['name.required', 'name.min', 'name.max']),
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'Nome completo do usuário.', 'example' => 'Ana Lima'],
            'role' => ['description' => 'Papel: owner, admin, professional ou receptionist.', 'example' => 'professional'],
            'is_active' => ['description' => 'Status do usuário (true = ativo, false = inativo).', 'example' => true],
            'is_professional' => ['description' => 'Só com role owner: verdadeiro cria o perfil profissional de quem ainda não tem e exige job_title. Ignorado nos outros papéis.', 'example' => false],
            'job_title' => ['description' => 'Função exibida na equipe (até 80 caracteres). Obrigatória com role professional, ou owner com is_professional verdadeiro, quando o usuário ainda não tem perfil profissional; ignorada nos outros casos.', 'example' => 'Biomédica esteta'],
            ...Arr::except($this->professionalBodyParameters(), ['name', 'job_title']),
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function profileRules(): array
    {
        $unlessAssigningAttendingRole = Rule::excludeIf(fn (): bool => ! $this->assignsAttendingRole());
        $rules = Arr::except($this->professionalRules(), 'name');
        $rules['job_title'] = ['nullable', ...array_diff($rules['job_title'], ['required'])];

        return array_map(
            fn (array $rules): array => [$unlessAssigningAttendingRole, ...$rules],
            $rules,
        );
    }
}
