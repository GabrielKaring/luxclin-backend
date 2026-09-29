<?php

declare(strict_types=1);

namespace App\Http\Requests\Professional\Concerns;

use App\Rules\IsActiveClinicProcedure;

trait InteractsWithProfessionalRules
{
    /**
     * @return array<string, mixed>
     */
    protected function professionalRules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'job_title' => ['required', 'string', 'max:80'],
            'council_registration' => ['nullable', 'string', 'max:40'],
            'procedure_ids' => ['nullable', 'array'],
            'procedure_ids.*' => ['bail', 'uuid', 'distinct', new IsActiveClinicProcedure],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function professionalMessages(): array
    {
        return [
            'name.required' => 'O nome é obrigatório.',
            'name.min' => 'O nome deve ter pelo menos 2 caracteres.',
            'job_title.required' => 'A função é obrigatória.',
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function professionalBodyParameters(): array
    {
        return [
            'name' => ['description' => 'Nome completo do profissional.', 'example' => 'Ana Lima'],
            'job_title' => ['description' => 'Função exibida na equipe (até 80 caracteres).', 'example' => 'Biomédica esteta'],
            'council_registration' => ['description' => 'Registro no conselho de classe (até 40 caracteres). Nulo ou omitido deixa sem registro.', 'example' => 'CRBM 12345'],
            'procedure_ids' => ['description' => 'IDs dos procedimentos ativos da clínica que o profissional executa.', 'example' => []],
        ];
    }
}
