<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\Enums\AppointmentStatus;
use App\Enums\Weekday;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Repositories\Contracts\AppointmentRepositoryInterface;

/**
 * Marcação dos agendamentos que precisam ser realinhados com o cliente depois
 * de a clínica deixar de atender em um dia da semana.
 *
 * O aviso é gravado no próprio agendamento, e não deduzido da grade na leitura:
 * reabrir o dia depois não desfaz a conversa que a recepção já pode ter tido
 * com o cliente.
 */
class AppointmentReviewFlagging
{
    public function __construct(
        private readonly AppointmentRepositoryInterface $appointments,
    ) {}

    /**
     * @param  list<Weekday> 
     * @return array<int, int> 
     */
    public function flagClosedWeekdays(Clinic $clinic, array $weekdays): array
    {
        if ($weekdays === []) {
            return [];
        }

        $counts = [];

        foreach ($this->appointments->openStartingAfter($clinic->id, now()) as $appointment) {
            $weekday = $this->weekdayOf($clinic, $appointment);

            if (! in_array($weekday, $weekdays, true)) {
                continue;
            }

            $this->appointments->update($appointment, [
                'status' => AppointmentStatus::Pending,
                'review_reason' => $this->reason($weekday),
            ]);

            $counts[$weekday->value] = ($counts[$weekday->value] ?? 0) + 1;
        }

        ksort($counts);

        return $counts;
    }

    /**
     * Dia da semana em que o agendamento acontece para quem está na clínica.
     *
     * O instante é persistido em UTC, e ler o dia por ele marcaria o
     * agendamento errado nas bordas: 22h de sexta em São Paulo é sábado em UTC.
     */
    private function weekdayOf(Clinic $clinic, Appointment $appointment): Weekday
    {
        return Weekday::fromDate($appointment->starts_at->copy()->setTimezone($clinic->timezone));
    }

    /**
     * Texto que a recepção lê ao ligar para o cliente: diz o que mudou e o que
     * precisa ser feito, porque é ele que aparece na tela de quem atende o
     * telefone.
     */
    private function reason(Weekday $weekday): string
    {
        return sprintf(
            'A clínica deixou de atender %s. Combine um novo horário com o cliente.',
            $weekday->recurringLabel(),
        );
    }
}
