<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use Illuminate\Validation\Rule;

/**
 * Busca, filtro de ativo e tamanho de página das listagens de cadastro.
 */
trait InteractsWithListingQuery
{
    use InteractsWithPageSize;

    /**
     * Normaliza o filtro `active` em booleano de três estados (true/false/null).
     */
    public function activeFilter(): ?bool
    {
        return match ($this->query('active')) {
            'true', '1' => true,
            'false', '0' => false,
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function listingRules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'active' => ['nullable', Rule::in(['true', 'false', '1', '0'])],
            ...$this->pageSizeRules(),
        ];
    }

    /**
     * Sem exemplo fixo o Scribe sorteia um valor do `Rule::in` a cada geração, e a spec versionada
     * deixaria de sair igual em toda máquina.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function listingQueryParameters(string $searchDescription, string $searchExample): array
    {
        return [
            'search' => [
                'description' => $searchDescription,
                'example' => $searchExample,
            ],
            'active' => [
                'description' => 'Filtra por ativo: true, false, 1 ou 0.',
                'example' => 'true',
            ],
            ...$this->pageSizeQueryParameters(),
        ];
    }
}
