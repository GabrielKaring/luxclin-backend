<?php

declare(strict_types=1);

namespace App\Http\Requests\Analytics;

use App\Enums\AgeBand;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ShowAgeBandPropensityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'age_band' => ['required', Rule::in(AgeBand::recommendableLabels())],
        ];
    }

    public function messages(): array
    {
        return [
            'age_band.required' => 'O campo age_band é obrigatório.',
            'age_band.in' => 'A faixa etária informada não recebe recomendação.',
        ];
    }

    public function ageBand(): AgeBand
    {
        return AgeBand::fromLabel((string) $this->validated('age_band'));
    }

    public function queryParameters(): array
    {
        return [
            'age_band' => [
                'description' => 'Faixa etária, entre as listadas em /analytics/age-bands.',
                'example' => '25-34',
            ],
        ];
    }
}
