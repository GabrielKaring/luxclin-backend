<?php

declare(strict_types=1);

namespace App\Http\Requests\Professional\Concerns;

use App\Rules\IsActiveClinicProcedure;
use App\Services\Professional\ProfessionalService;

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
            'name.max' => 'O nome pode ter no máximo 255 caracteres.',
            'job_title.required' => ProfessionalService::JOB_TITLE_REQUIRED_MESSAGE,
            'job_title.max' => 'A função pode ter no máximo 80 caracteres.',
            'council_registration.max' => 'O registro profissional pode ter no máximo 40 caracteres.',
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
