<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Enums\PageSize;
use Illuminate\Validation\Rule;

/**
 * Busca, filtro de ativo e tamanho de página das listagens de cadastro.
 */
trait InteractsWithListingQuery
{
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

    public function perPage(): int
    {
        return $this->enum('per_page', PageSize::class)?->value ?? PageSize::DEFAULT;
    }

    /**
     * @return array<string, mixed>
     */
    protected function listingRules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'active' => ['nullable', Rule::in(['true', 'false', '1', '0'])],
            'per_page' => ['bail', 'nullable', 'integer', Rule::enum(PageSize::class)],
        ];
    }

    /**
     * Sem exemplo fixo o Scribe sorteia um valor do `Rule::in` e do `Rule::enum`
     * a cada geração, e a spec versionada deixaria de sair igual em toda máquina.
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
            'per_page' => [
                'description' => 'Itens por página: 10, 25, 50 ou 100. Ausente, 15.',
                'example' => PageSize::TwentyFive->value,
            ],
        ];
    }
}
