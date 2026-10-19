<?php

declare(strict_types=1);

namespace App\Http\Requests\Clinic;

use App\Rules\AtLeastOneOpenWeekday;
use App\Rules\ClosingAfterOpening;
use App\Rules\DocumentNotFrozen;
use App\Rules\HalfHourTime;
use App\Rules\UniqueClinicDocument;
use App\Rules\ValidCnpj;
use Illuminate\Foundation\Http\FormRequest;

class UpdateClinicSettingsRequest extends FormRequest
{
    private const EXAMPLE_OPENING = '08:00';

    private const EXAMPLE_CLOSING = '18:00';

    private const EXAMPLE_SATURDAY_CLOSING = '12:00';

    public const BUSINESS_HOURS_EXAMPLE = [
        ['weekday' => 0, 'is_open' => false, 'opening_time' => null, 'closing_time' => null],
        ['weekday' => 1, 'is_open' => true, 'opening_time' => self::EXAMPLE_OPENING, 'closing_time' => self::EXAMPLE_CLOSING],
        ['weekday' => 2, 'is_open' => true, 'opening_time' => self::EXAMPLE_OPENING, 'closing_time' => self::EXAMPLE_CLOSING],
        ['weekday' => 3, 'is_open' => true, 'opening_time' => self::EXAMPLE_OPENING, 'closing_time' => self::EXAMPLE_CLOSING],
        ['weekday' => 4, 'is_open' => true, 'opening_time' => self::EXAMPLE_OPENING, 'closing_time' => self::EXAMPLE_CLOSING],
        ['weekday' => 5, 'is_open' => true, 'opening_time' => self::EXAMPLE_OPENING, 'closing_time' => self::EXAMPLE_CLOSING],
        ['weekday' => 6, 'is_open' => true, 'opening_time' => self::EXAMPLE_OPENING, 'closing_time' => self::EXAMPLE_SATURDAY_CLOSING],
    ];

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
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:255'],
            'legal_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'document' => ['sometimes', 'nullable', 'bail', 'string', 'max:20', new ValidCnpj, new DocumentNotFrozen($this->user()?->clinic_id), new UniqueClinicDocument($this->user()?->clinic_id)],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'address' => ['sometimes', 'array'],
            'address.zip_code' => ['nullable', 'string', 'max:10'],
            'address.street' => ['nullable', 'string', 'max:255'],
            'address.number' => ['nullable', 'string', 'max:20'],
            'address.complement' => ['nullable', 'string', 'max:255'],
            'address.district' => ['nullable', 'string', 'max:255'],
            'address.city' => ['nullable', 'string', 'max:255'],
            'address.state' => ['nullable', 'string', 'size:2'],
            'timezone' => ['sometimes', 'required', 'timezone'],
            'uses_commission' => ['sometimes', 'boolean'],
            'notifications' => ['sometimes', 'array'],
            'notifications.appointment_reminder' => ['required_with:notifications', 'boolean'],
            'notifications.appointment_confirmation' => ['required_with:notifications', 'boolean'],
            'notifications.schedule_review' => ['required_with:notifications', 'boolean'],
            'opening_time' => ['required_without:business_hours', 'required_with:closing_time', 'date_format:H:i', new HalfHourTime],
            'closing_time' => ['required_without:business_hours', 'required_with:opening_time', 'date_format:H:i', new HalfHourTime, new ClosingAfterOpening],
            'business_hours' => ['sometimes', 'array', 'size:7', new AtLeastOneOpenWeekday],
            'business_hours.*.weekday' => ['required', 'integer', 'between:0,6', 'distinct'],
            'business_hours.*.is_open' => ['required', 'boolean'],
            'business_hours.*.opening_time' => ['nullable', 'required_if:business_hours.*.is_open,true', 'date_format:H:i', new HalfHourTime],
            'business_hours.*.closing_time' => ['nullable', 'required_if:business_hours.*.is_open,true', 'date_format:H:i', new HalfHourTime, new ClosingAfterOpening],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'document.'.ValidCnpj::class => 'Informe um CNPJ válido.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'document' => 'CNPJ',
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'timezone' => [
                'description' => 'Fuso horário IANA da clínica (ex.: America/Sao_Paulo). Opcional.',
                'example' => 'America/Sao_Paulo',
            ],
            'uses_commission' => [
                'description' => 'Se a clínica remunera o profissional por comissão. Desligada, o atendimento concluído não gera comissão.',
                'example' => true,
            ],
            'opening_time' => [
                'description' => 'Horário de abertura no formato H:i, em intervalos de 30 minutos.',
                'example' => self::EXAMPLE_OPENING,
            ],
            'closing_time' => [
                'description' => 'Horário de fechamento no formato H:i, posterior à abertura.',
                'example' => self::EXAMPLE_CLOSING,
            ],
            'business_hours' => [
                'description' => 'Grade semanal completa: exatamente sete objetos, um por dia da semana (0 é domingo). Ao menos um dia precisa ser atendido.',
                'example' => self::BUSINESS_HOURS_EXAMPLE,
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
                'example' => self::EXAMPLE_OPENING,
            ],
            'business_hours.*.closing_time' => [
                'description' => 'Fechamento do dia no formato H:i, posterior à abertura. Nulo em dia não atendido.',
                'example' => self::EXAMPLE_CLOSING,
            ],
            'name' => ['description' => 'Nome fantasia da clínica.', 'example' => 'Clínica Lumière'],
            'legal_name' => ['description' => 'Razão social.', 'example' => 'Lumière Estética Ltda'],
            'document' => ['description' => 'CNPJ, com ou sem máscara, gravado sem ela. Precisa ser válido e não pertencer a outra clínica. Pode ser trocado, mas não removido: nulo só é aceito pela clínica que ainda não tem CNPJ. Com assinatura paga, não pode ser trocado: só o suporte troca.', 'example' => '11.222.333/0001-81'],
            'email' => ['description' => 'E-mail de contato da clínica.', 'example' => 'contato@lumiere.com.br'],
            'phone' => ['description' => 'Telefone de contato.', 'example' => '(11) 3456-7890'],
            'address' => [
                'description' => 'Endereço agrupado. Campos ausentes ou nulos ficam em branco.',
                'example' => ['zip_code' => '01310-100', 'state' => 'SP'],
            ],
            'address.zip_code' => ['description' => 'CEP.', 'example' => '01310-100'],
            'address.street' => ['description' => 'Logradouro.', 'example' => 'Avenida Paulista'],
            'address.number' => ['description' => 'Número.', 'example' => '1000'],
            'address.complement' => ['description' => 'Complemento.', 'example' => 'Sala 12'],
            'address.district' => ['description' => 'Bairro.', 'example' => 'Bela Vista'],
            'address.city' => ['description' => 'Cidade.', 'example' => 'São Paulo'],
            'address.state' => ['description' => 'UF com duas letras.', 'example' => 'SP'],
            'notifications' => [
                'description' => 'Preferências de mensagens automáticas. Enviado, exige as três chaves.',
                'example' => [
                    'appointment_reminder' => true,
                    'appointment_confirmation' => true,
                    'schedule_review' => false,
                ],
            ],
            'notifications.appointment_reminder' => ['description' => 'Lembrete de agendamento ao paciente.', 'example' => true],
            'notifications.appointment_confirmation' => ['description' => 'Pedido de confirmação de presença ao paciente.', 'example' => true],
            'notifications.schedule_review' => ['description' => 'Alerta à equipe sobre agendamentos em revisão.', 'example' => false],
        ];
    }
}
