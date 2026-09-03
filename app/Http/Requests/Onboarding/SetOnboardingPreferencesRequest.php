<?php

declare(strict_types=1);

namespace App\Http\Requests\Onboarding;

use App\Rules\ClosingAfterOpening;
use App\Rules\HalfHourTime;
use Illuminate\Foundation\Http\FormRequest;

class SetOnboardingPreferencesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * As mesmas regras da configuração da clínica: a janela do onboarding vira
     * a grade semanal, então precisa caber nela.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'timezone' => ['required', 'timezone'],
            'opening_time' => ['required', 'date_format:H:i', new HalfHourTime],
            'closing_time' => ['required', 'date_format:H:i', new HalfHourTime, new ClosingAfterOpening],
            'uses_commission' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'timezone' => [
                'description' => 'Fuso horário IANA da clínica.',
                'example' => 'America/Sao_Paulo',
            ],
            'opening_time' => [
                'description' => 'Horário de abertura no formato H:i, em intervalos de 30 minutos.',
                'example' => '08:00',
            ],
            'closing_time' => [
                'description' => 'Horário de fechamento no formato H:i, posterior à abertura.',
                'example' => '18:00',
            ],
            'uses_commission' => [
                'description' => 'Se a clínica remunera o profissional por comissão.',
                'example' => true,
            ],
        ];
    }
}
