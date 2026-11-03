<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\Concerns;

use App\Enums\Gender;
use Illuminate\Validation\Rule;

trait InteractsWithClientImportOptions
{
    /**
     * @return array<string, mixed>
     */
    protected function defaultGenderRules(): array
    {
        return [
            'default_gender' => ['nullable', Rule::enum(Gender::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function defaultGenderMessages(): array
    {
        return [
            'default_gender.enum' => 'Gênero padrão inválido. Use male, female ou other.',
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function importOptionsBodyParameters(string $mappingIndexScope): array
    {
        return [
            'mapping' => ['description' => "Associação completa {campo: índice da coluna}, com o índice começando em 0{$mappingIndexScope}. Campos: full_name, cpf, birth_date, phone, email, gender, guardian_name, guardian_cpf, notes. Sem ela, vale a associação automática pelo cabeçalho, e as linhas são recusadas por cada obrigatório que ficar sem coluna.", 'example' => ['full_name' => 0, 'cpf' => 1, 'birth_date' => 2, 'phone' => 3]],
            'default_gender' => ['description' => 'Gênero das linhas sem gênero: male, female ou other. Sem ele, essas linhas são recusadas.', 'example' => 'female'],
        ];
    }
}
