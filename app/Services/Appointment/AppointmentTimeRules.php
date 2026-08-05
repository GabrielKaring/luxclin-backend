<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\Enums\Weekday;
use App\Models\Clinic;
use App\Models\ClinicBusinessHour;
use App\Repositories\Contracts\ClinicBusinessHourRepositoryInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use RuntimeException;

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

    public function __construct(
        private readonly ClinicBusinessHourRepositoryInterface $businessHours,
    ) {}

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
     * Recusa dia não atendido e horário fora da janela daquele dia. O
     * atendimento precisa começar depois da abertura e terminar até o
     * fechamento — o que também barra quem atravessa a virada do dia.
     *
     * @throws ValidationException
     */
    public function assertWithinBusinessHours(Clinic $clinic, Carbon $startsAt, Carbon $endsAt): void
    {
        $localStart = $startsAt->copy()->setTimezone($clinic->timezone);
        $localEnd = $endsAt->copy()->setTimezone($clinic->timezone);

        $schedule = $this->businessHours->forClinic($clinic->id);
        $day = $this->dayOf($schedule, $localStart);

        if (! $day->is_open) {
            throw ValidationException::withMessages([
                'starts_at' => [$this->closedDayMessage($schedule, $localStart)],
            ]);
        }

        [$opening, $closing] = $this->windowOf($day, $localStart);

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

    /**
     * Abertura e fechamento do dia, ou null quando a clínica não atende.
     *
     * Existe para a grade de slots usar a mesma resolução da validação. A data
     * é normalizada para o fuso da clínica aqui dentro: receber o instante em
     * UTC e resolver o dia por ele devolveria a janela do dia vizinho.
     *
     * @return array{Carbon, Carbon}|null
     */
    public function businessWindowFor(Clinic $clinic, Carbon $date): ?array
    {
        $localDay = $date->copy()->setTimezone($clinic->timezone);

        $day = $this->dayOf($this->businessHours->forClinic($clinic->id), $localDay);

        return $day->is_open ? $this->windowOf($day, $localDay) : null;
    }

    /**
     * Linha da grade correspondente ao dia local pedido.
     *
     * Grade incompleta é defeito de dados, não pedido inválido: recusar como
     * fechado faria a clínica parecer que nunca atende, e aceitar faria o
     * agendamento passar sem janela. Falhar alto é o que expõe o problema.
     */
    private function dayOf(Collection $schedule, Carbon $localDay): ClinicBusinessHour
    {
        return $schedule->get(Weekday::fromDate($localDay)->value)
            ?? throw new RuntimeException(
                "Clínica sem grade de funcionamento para o dia solicitado: {$localDay->toDateString()}."
            );
    }

    /**
     * Abertura e fechamento de um dia aberto, posicionados na data local.
     *
     * @return array{Carbon, Carbon}
     */
    private function windowOf(ClinicBusinessHour $day, Carbon $localDay): array
    {
        return [
            $localDay->copy()->setTimeFromTimeString($this->time($day, $day->opening_time, 'opening_time')),
            $localDay->copy()->setTimeFromTimeString($this->time($day, $day->closing_time, 'closing_time')),
        ];
    }

    /**
     * Dia aberto sem janela é o mesmo defeito de dados que a grade ausente, e
     * merece a mesma falha explícita: deixar o nulo seguir só produziria erro de
     * parse de data mais adiante, sem dizer o que está errado.
     */
    private function time(ClinicBusinessHour $day, ?string $value, string $field): string
    {
        return $value ?? throw new RuntimeException(
            "Dia atendido sem {$field} definido na grade da clínica: {$day->clinic_id}."
        );
    }

    /**
     * Recusa do dia fechado, já apontando quando a clínica volta a atender —
     * sem isso, quem marca só descobre o dia certo por tentativa e erro.
     */
    private function closedDayMessage(Collection $schedule, Carbon $localDay): string
    {
        $next = $this->nextOpenDate($schedule, $localDay);

        if ($next === null) {
            return 'A clínica não atende neste dia.';
        }

        return sprintf(
            'A clínica não atende neste dia. A próxima data em que a clínica atende é %s.',
            $next->format('d/m/Y'),
        );
    }

    /**
     * Primeira data atendida depois do dia recusado.
     *
     * A varredura começa no dia seguinte porque o dia recusado é, por
     * definição, fechado — e todo horário que chega aqui é futuro, garantido
     * pela antecedência mínima na criação e pela recusa de agendamento passado
     * na edição.
     */
    private function nextOpenDate(Collection $schedule, Carbon $localDay): ?Carbon
    {
        foreach (range(1, 6) as $daysAhead) {
            $candidate = $localDay->copy()->addDays($daysAhead);

            if ($schedule->get(Weekday::fromDate($candidate)->value)?->is_open === true) {
                return $candidate;
            }
        }

        return null;
    }
}
