<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Enums\PageSize;
use Illuminate\Validation\Rule;

/**
 * Tamanho de página das listagens paginadas.
 */
trait InteractsWithPageSize
{
    public function perPage(): int
    {
        return $this->enum('per_page', PageSize::class)?->value ?? PageSize::DEFAULT;
    }

    /**
     * @return array<string, mixed>
     */
    protected function pageSizeRules(): array
    {
        return [
            'per_page' => ['bail', 'nullable', 'integer', Rule::enum(PageSize::class)],
        ];
    }

    /**
     * Sem exemplo fixo o Scribe sorteia um valor do `Rule::enum` a cada geração, e a spec versionada
     * deixaria de sair igual em toda máquina.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function pageSizeQueryParameters(): array
    {
        return [
            'per_page' => [
                'description' => 'Itens por página: 10, 25, 50 ou 100. Ausente, 15.',
                'example' => PageSize::TwentyFive->value,
            ],
        ];
    }
}
