<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\Models\Clinic;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Regras de horário do agendamento, compartilhadas entre a recepção e o portal
 * do cliente: como o horário pedido é interpretado, a antecedência mínima e a
 * janela de funcionamento da clínica.
 *
 * Interpretar o horário e conferir as regras andam juntos de propósito: elas são
 * de relógio de parede, e separar as duas coisas foi o que produziu, no caminho
 * da recepção, tanto recusa de horário válido quanto aceite com a clínica
 * fechada.
 */
class AppointmentTimeRules
{
    /** Antecedência mínima para criar um agendamento (horas). */
    private const MIN_ADVANCE_HOURS = 1;

    /**
     * Interpreta o horário pedido no fuso da clínica e devolve o instante em
     * UTC. String com offset vale pelo offset; sem offset, é hora local da
     * clínica — quem agenda raciocina no relógio da recepção.
     *
     * A normalização não é cosmética: a coluna é `timestamp` sem fuso e o
     * Eloquent grava o relógio de parede do Carbon, então um valor ainda
     * deslocado seria persistido — e comparado nas checagens de conflito — com o
     * fuso perdido.
     */
    public function parse(Clinic $clinic, string $startsAt): Carbon
    {
        return Carbon::parse($startsAt, $clinic->timezone)->utc();
    }

    /**
     * Primeiro instante agendável. Também define o piso da grade de slots, para
     * que sugestão e validação nunca discordem.
     */
    public function minimumStart(): Carbon
    {
        return now()->addHours(self::MIN_ADVANCE_HOURS);
    }

    /**
     * Recusa horário sem a antecedência mínima — o que inclui horário passado.
     *
     * @throws ValidationException
     */
    public function assertMinimumAdvance(Carbon $startsAt): void
    {
        if ($startsAt->lt($this->minimumStart())) {
            throw ValidationException::withMessages([
                'starts_at' => [sprintf(
                    'O agendamento deve ter no mínimo %d hora de antecedência.',
                    self::MIN_ADVANCE_HOURS,
                )],
            ]);
        }
    }

    /**
     * Recusa horário fora da janela de funcionamento. O atendimento precisa
     * começar depois da abertura e terminar até o fechamento — o que também
     * barra quem atravessa a virada do dia.
     *
     * @throws ValidationException
     */
    public function assertWithinBusinessHours(Clinic $clinic, Carbon $startsAt, Carbon $endsAt): void
    {
        $localStart = $startsAt->copy()->setTimezone($clinic->timezone);
        $localEnd = $endsAt->copy()->setTimezone($clinic->timezone);

        $opening = $localStart->copy()->setTimeFromTimeString($clinic->opening_time);
        $closing = $localStart->copy()->setTimeFromTimeString($clinic->closing_time);

        if ($localStart->lt($opening) || $localEnd->gt($closing)) {
            throw ValidationException::withMessages([
                'starts_at' => [sprintf(
                    'O atendimento precisa ocorrer dentro do horário de funcionamento da clínica (%s às %s).',
                    $opening->format('H:i'),
                    $closing->format('H:i'),
                )],
            ]);
        }
    }
}
