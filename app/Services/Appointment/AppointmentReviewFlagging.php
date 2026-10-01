<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\Enums\AppointmentStatus;
use App\Enums\Weekday;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\MaintenanceWindow;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Support\Carbon;

class AppointmentReviewFlagging
{
    private const MAINTENANCE_MOMENT_FORMAT = 'd/m/Y H:i';

    public function __construct(
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly UserRepositoryInterface $users,
    ) {}

    /**
     * Trava os profissionais dos candidatos antes das linhas deles, na ordem
     * global, e marca só o que continua fora da grade depois da trava.
     *
     * @param  array<int, array{is_open: bool, opening_time: string|null, closing_time: string|null}>  $before  grade antes da gravação, por dia da semana
     * @param  array<int, array{is_open: bool, opening_time: string|null, closing_time: string|null}>  $after  grade depois da gravação, por dia da semana
     * @return array<int, int> quantos foram marcados, por dia da semana
     */
    public function flagOutsideSchedule(Clinic $clinic, array $before, array $after): array
    {
        $candidates = $this->appointments->openStartingAfter($clinic->id, now())
            ->filter(fn (Appointment $appointment): bool => $this->leftOutOn($clinic, $appointment, $before, $after) !== null);

        if ($candidates->isEmpty()) {
            return [];
        }

        $this->users->lockForNoKeyUpdate($candidates->pluck('professional_id')->unique()->values()->all());

        $counts = [];

        foreach ($this->appointments->lockStillOpen($clinic->id, $candidates->pluck('id')->all()) as $appointment) {
            $weekday = $this->leftOutOn($clinic, $appointment, $before, $after);

            if ($weekday === null) {
                continue;
            }

            $this->appointments->update($appointment, [
                'status' => AppointmentStatus::Pending,
                'review_reason' => $this->reason($weekday, $after[$weekday->value]['is_open'] ?? false),
            ]);

            $counts[$weekday->value] = ($counts[$weekday->value] ?? 0) + 1;
        }

        ksort($counts);

        return $counts;
    }

    /**
     * Quem ainda está em aberto na sala e começa durante a manutenção, depois
     * de agora, volta para pendente com o período da parada.
     *
     * @return int quantos foram marcados
     */
    public function flagUnderRoomMaintenance(MaintenanceWindow $window, string $timezone): int
    {
        $affected = $this->appointments->openInRoomOverlapping(
            $window->clinic_id,
            $window->maintainable_id,
            $window->starts_at,
            $window->ends_at,
            now(),
        );

        foreach ($affected as $appointment) {
            $this->appointments->update($appointment, [
                'status' => AppointmentStatus::Pending,
                'review_reason' => sprintf(
                    'A sala %s estará em manutenção de %s a %s. Combine um novo horário com o cliente.',
                    $appointment->room->name,
                    $window->starts_at->copy()->setTimezone($timezone)->format(self::MAINTENANCE_MOMENT_FORMAT),
                    $window->ends_at->copy()->setTimezone($timezone)->format(self::MAINTENANCE_MOMENT_FORMAT),
                ),
            ]);
        }

        return $affected->count();
    }

    /**
     * Quem ainda está em aberto com o profissional e começa depois de agora
     * volta para pendente, para ser remarcado com outro ou cancelado.
     *
     * @return int quantos foram marcados
     */
    public function flagForDeactivatedProfessional(User $professional): int
    {
        $this->users->lockForNoKeyUpdate([$professional->id]);

        $affected = $this->appointments->openForProfessionalStartingAfter($professional->clinic_id, $professional->id, now());

        foreach ($affected as $appointment) {
            $this->appointments->update($appointment, [
                'status' => AppointmentStatus::Pending,
                'review_reason' => sprintf(
                    'O profissional %s foi desativado. Remarque com outro profissional ou cancele.',
                    $professional->name,
                ),
            ]);
        }

        return $affected->count();
    }

    /**
     * O dia da semana em que o agendamento cabia na grade antiga e não cabe na
     * nova; null quando a mudança não o deixa de fora.
     *
     * @param  array<int, array{is_open: bool, opening_time: string|null, closing_time: string|null}>  $before
     * @param  array<int, array{is_open: bool, opening_time: string|null, closing_time: string|null}>  $after
     */
    private function leftOutOn(Clinic $clinic, Appointment $appointment, array $before, array $after): ?Weekday
    {
        [$start, $end] = $this->localInterval($clinic, $appointment);

        $weekday = Weekday::fromDate($start);

        $leftOut = $this->fits($before[$weekday->value] ?? null, $start, $end)
            && ! $this->fits($after[$weekday->value] ?? null, $start, $end);

        return $leftOut ? $weekday : null;
    }

    /**
     * Intervalo do agendamento no fuso de quem está na clínica.
     *
     * O instante é persistido em UTC, e ler o dia por ele marcaria o
     * agendamento errado nas bordas: 22h de sexta em São Paulo é sábado em UTC.
     *
     * @return array{Carbon, Carbon}
     */
    private function localInterval(Clinic $clinic, Appointment $appointment): array
    {
        return [
            $appointment->starts_at->copy()->setTimezone($clinic->timezone),
            $appointment->ends_at->copy()->setTimezone($clinic->timezone),
        ];
    }

    /**
     * Se o agendamento cabe inteiro na janela daquele dia.
     *
     * Mesma comparação que a criação faz, para que os dois lados concordem sobre
     * o que é um horário válido: começa não antes da abertura e termina não
     * depois do fechamento.
     *
     * @param  array{is_open: bool, opening_time: string|null, closing_time: string|null}|null  $day
     */
    private function fits(?array $day, Carbon $start, Carbon $end): bool
    {
        if ($day === null || ! $day['is_open'] || $day['opening_time'] === null || $day['closing_time'] === null) {
            return false;
        }

        return $start->gte($start->copy()->setTimeFromTimeString($day['opening_time']))
            && $end->lte($start->copy()->setTimeFromTimeString($day['closing_time']));
    }

    private function reason(Weekday $weekday, bool $stillOpen): string
    {
        return $stillOpen
            ? sprintf(
                'A clínica encurtou o atendimento %s e este horário ficou de fora. Combine um novo horário com o cliente.',
                $weekday->recurringLabel(),
            )
            : sprintf(
                'A clínica deixou de atender %s. Combine um novo horário com o cliente.',
                $weekday->recurringLabel(),
            );
    }
}
