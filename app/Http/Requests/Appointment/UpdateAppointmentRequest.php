<?php

declare(strict_types=1);

namespace App\Http\Requests\Appointment;

use App\Http\Requests\Appointment\Concerns\InteractsWithAppointmentRules;
use Illuminate\Foundation\Http\FormRequest;

class UpdateAppointmentRequest extends FormRequest
{
    use InteractsWithAppointmentRules;

    /**
     * O payload é completo, como manda o PUT. `client_id` fica de fora de
     * propósito: trocar o paciente não é editar o agendamento, é outro
     * agendamento.
     */
    public function rules(): array
    {
        return $this->appointmentRules();
    }

    public function bodyParameters(): array
    {
        return [
            ...$this->appointmentBodyParameters(),
            'starts_at' => [
                'description' => 'Novo início do agendamento (ISO 8601). Sem offset, vale o fuso da clínica; deve caber no horário de funcionamento. Mudar o horário exige 1h de antecedência e devolve o agendamento para pendente; reenviar o horário atual permite editar os demais campos a qualquer momento.',
                'example' => '2026-07-10T15:00:00',
            ],
            'notes' => [
                'description' => 'Observações do agendamento (opcional, máx. 1000 caracteres). Omitir limpa o valor anterior.',
                'example' => 'Cliente remarcou por telefone.',
            ],
        ];
    }
}
