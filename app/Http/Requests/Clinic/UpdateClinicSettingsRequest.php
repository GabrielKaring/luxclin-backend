<?php

declare(strict_types=1);

namespace App\Http\Requests\Clinic;

use App\Rules\AtLeastOneOpenWeekday;
use App\Rules\ClosingAfterOpening;
use App\Rules\HalfHourTime;
use Illuminate\Foundation\Http\FormRequest;

class UpdateClinicSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * A grade semanal chega inteira ou não chega: são sempre os sete dias, um
     * por `weekday`, para que salvar o formulário nunca deixe metade da semana
     * com a configuração antiga.
     *
     * A janela única (`opening_time`/`closing_time`) continua aceita enquanto a
     * tela que a edita não for substituída pela da grade; sem a grade no corpo,
     * ela segue obrigatória como sempre foi.
     */
    public function rules(): array
    {
        return [
            'timezone' => ['sometimes', 'required', 'timezone'],
            'opening_time' => ['required_without:business_hours', 'required_with:closing_time', 'date_format:H:i', new HalfHourTime],
            'closing_time' => ['required_without:business_hours', 'required_with:opening_time', 'date_format:H:i', new HalfHourTime, new ClosingAfterOpening],
            'business_hours' => ['sometimes', 'array', 'size:7', new AtLeastOneOpenWeekday],
            'business_hours.*.weekday' => ['required', 'integer', 'between:0,6', 'distinct'],
            'business_hours.*.is_open' => ['required', 'boolean'],
            'business_hours.*.opening_time' => ['nullable', 'required_if:business_hours.*.is_open,true', 'date_format:H:i', new HalfHourTime],
            'business_hours.*.closing_time' => ['nullable', 'required_if:business_hours.*.is_open,true', 'date_format:H:i', new HalfHourTime, new ClosingAfterOpening],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'timezone' => [
                'description' => 'Fuso horário IANA da clínica (ex.: America/Sao_Paulo). Opcional.',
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
            'business_hours' => [
                'description' => 'Grade semanal completa: exatamente sete objetos, um por dia da semana (0 é domingo). Ao menos um dia precisa ser atendido.',
                'example' => [
                    ['weekday' => 0, 'is_open' => false, 'opening_time' => null, 'closing_time' => null],
                    ['weekday' => 1, 'is_open' => true, 'opening_time' => '08:00', 'closing_time' => '18:00'],
                    ['weekday' => 2, 'is_open' => true, 'opening_time' => '08:00', 'closing_time' => '18:00'],
                    ['weekday' => 3, 'is_open' => true, 'opening_time' => '08:00', 'closing_time' => '18:00'],
                    ['weekday' => 4, 'is_open' => true, 'opening_time' => '08:00', 'closing_time' => '18:00'],
                    ['weekday' => 5, 'is_open' => true, 'opening_time' => '08:00', 'closing_time' => '18:00'],
                    ['weekday' => 6, 'is_open' => true, 'opening_time' => '08:00', 'closing_time' => '12:00'],
                ],
            ],
            'business_hours.*.weekday' => [
                'description' => 'Dia da semana, de 0 (domingo) a 6 (sábado), sem repetir.',
                'example' => 1,
            ],
            'business_hours.*.is_open' => [
                'description' => 'Se a clínica atende nesse dia.',
                'example' => true,
            ],
            'business_hours.*.opening_time' => [
                'description' => 'Abertura do dia no formato H:i, em intervalos de 30 minutos. Nulo em dia não atendido.',
                'example' => '08:00',
            ],
            'business_hours.*.closing_time' => [
                'description' => 'Fechamento do dia no formato H:i, posterior à abertura. Nulo em dia não atendido.',
                'example' => '18:00',
            ],
        ];
    }
}
