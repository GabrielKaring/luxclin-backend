<?php

declare(strict_types=1);

namespace App\Http\Requests\Analytics\Concerns;

use App\Enums\AgeBand;
use Illuminate\Validation\Rule;

/**
 * A faixa etária das rotas de recomendação: só as que recebem recomendação.
 */
trait InteractsWithAgeBand
{
    public function ageBand(): AgeBand
    {
        return AgeBand::fromLabel((string) $this->validated('age_band'));
    }

    /**
     * @return array<string, mixed>
     */
    protected function ageBandRules(): array
    {
        return [
            'age_band' => ['required', Rule::in(AgeBand::recommendableLabels())],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function ageBandMessages(): array
    {
        return [
            'age_band.required' => 'O campo age_band é obrigatório.',
            'age_band.in' => 'A faixa etária informada não recebe recomendação.',
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    protected function ageBandQueryParameter(): array
    {
        return [
            'age_band' => [
                'description' => 'Faixa etária, entre as listadas em /analytics/age-bands.',
                'example' => '25-34',
            ],
        ];
    }
}
