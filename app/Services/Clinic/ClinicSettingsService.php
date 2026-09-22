<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Enums\Weekday;
use App\Exceptions\ClinicScheduleException;
use App\Models\Clinic;
use App\Models\ClinicBusinessHour;
use App\Models\User;
use App\Repositories\Contracts\ClinicBusinessHourRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Services\Appointment\AppointmentReviewFlagging;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

class ClinicSettingsService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicBusinessHourRepositoryInterface $businessHours,
        private readonly AppointmentReviewFlagging $reviewFlagging,
    ) {}

    /**
     * Configuração da clínica do ator: fuso, janela padrão e grade semanal.
     *
     * @throws ModelNotFoundException
     */
    public function show(User $actor): Clinic
    {
        return $this->withSchedule($this->clinic($actor));
    }

    /**
     * Atualiza a configuração da própria clínica do ator. O escopo pelo
     * `clinic_id` do ator garante que nenhuma outra clínica é alcançável.
     *
     * A grade semanal e a janela padrão entram pelo mesmo `PUT`, mas por
     * caminhos diferentes: com a grade no corpo, ela manda; sem ela, a janela
     * editada na tela antiga é propagada para os dias atendidos, para que
     * salvar ali continue mudando o funcionamento de verdade.
     *
     * Mudar o funcionamento deixa agendamentos órfãos na agenda — o dia que
     * fechou, mas também a janela que encurtou —, então a marcação deles
     * acontece na mesma transação da gravação: grade nova sem os agendamentos
     * marcados, ou o contrário, seria uma agenda que ninguém sabe que ficou
     * inválida.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ModelNotFoundException
     */
    public function update(User $actor, array $data): ClinicSettingsUpdate
    {
        $clinic = $this->clinic($actor);
        $schedule = $data['business_hours'] ?? null;

        unset($data['business_hours']);

        $data = $this->flattenNotifications($this->flattenAddress($data));

        return DB::transaction(function () use ($clinic, $data, $schedule): ClinicSettingsUpdate {
            $before = $this->scheduleShape($clinic->id);

            if ($schedule !== null) {
                $this->businessHours->syncForClinic(
                    $clinic->id,
                    array_map(fn (array $day): array => $this->dayToRow($day), $schedule),
                );
            } elseif (isset($data['opening_time'], $data['closing_time'])) {
                $this->businessHours->applyWindowForClinic($clinic->id, $data['opening_time'], $data['closing_time']);
            }

            $after = $this->scheduleShape($clinic->id);

            // Salvamento que não mexeu no funcionamento não tem agendamento a
            // rever, e varrer a agenda para descobrir isso seria pura conta.
            $flagged = $before === $after
                ? []
                : $this->reviewFlagging->flagOutsideSchedule($clinic, $before, $after);

            return new ClinicSettingsUpdate(
                $this->withSchedule($this->clinics->update($clinic, $data)),
                $this->flaggedPayload($flagged),
            );
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function flattenNotifications(array $data): array
    {
        if (! isset($data['notifications'])) {
            return $data;
        }

        $notifications = $data['notifications'];
        unset($data['notifications']);

        return [
            ...$data,
            'notify_appointment_reminder' => $notifications['appointment_reminder'],
            'notify_appointment_confirmation' => $notifications['appointment_confirmation'],
            'notify_schedule_review' => $notifications['schedule_review'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function flattenAddress(array $data): array
    {
        if (! isset($data['address'])) {
            return $data;
        }

        $address = $data['address'];
        unset($data['address']);

        return [...$data, ...$address];
    }

    /**
     * A grade como a comparação de antes e depois a consome: por dia da semana,
     * só o que decide se um horário cabe.
     *
     * Ler o depois do banco, em vez de assumir o payload, faz o caminho da grade
     * e o da janela legada serem medidos pela mesma régua — os dois mudam o
     * funcionamento, e os dois podem deixar agendamento para trás.
     *
     * @return array<int, array{is_open: bool, opening_time: string|null, closing_time: string|null}>
     */
    private function scheduleShape(string $clinicId): array
    {
        return $this->businessHours->forClinic($clinicId)
            ->map(fn (ClinicBusinessHour $day): array => [
                'is_open' => $day->is_open,
                'opening_time' => $day->opening_time,
                'closing_time' => $day->closing_time,
            ])
            ->all();
    }

    /**
     * Contagem por dia como o front a consome: um objeto por dia marcado, em
     * ordem de dia. Dia sem nada a revisar fica de fora, para a tela não ter de
     * filtrar zeros antes de avisar a recepção.
     *
     * @param  array<int, int>  $counts
     * @return list<array{weekday: int, count: int}>
     */
    private function flaggedPayload(array $counts): array
    {
        return array_map(
            fn (int $weekday, int $count): array => ['weekday' => $weekday, 'count' => $count],
            array_keys($counts),
            array_values($counts),
        );
    }

    /**
     * @throws ModelNotFoundException
     */
    private function clinic(User $actor): Clinic
    {
        return $this->clinics->find($actor->clinic_id) ?? throw new ModelNotFoundException;
    }

    /**
     * Anexa a grade da semana, em ordem de dia, à clínica devolvida.
     *
     * Semana incompleta falha alto, pelo mesmo motivo que a gravação: o
     * contrato promete os sete dias, e devolver menos faria a tela desenhar uma
     * semana com buracos como se fosse a configuração real.
     *
     * @throws ClinicScheduleException
     */
    private function withSchedule(Clinic $clinic): Clinic
    {
        $schedule = $this->businessHours->forClinic($clinic->id)->sortKeys()->values();

        if ($schedule->count() !== count(Weekday::cases())) {
            throw ClinicScheduleException::incompleteWeek($clinic->id);
        }

        return $clinic->setRelation('businessHours', $schedule);
    }

    /**
     * Traduz um dia do payload para a linha da grade.
     *
     * Dia não atendido é gravado sem janela: horário que não vale para nada
     * convidaria alguém a lê-lo sem checar antes se o dia é atendido.
     *
     * @param  array<string, mixed>  $day
     * @return array{weekday: int, is_open: bool, opening_time: string|null, closing_time: string|null}
     */
    private function dayToRow(array $day): array
    {
        $isOpen = filter_var($day['is_open'], FILTER_VALIDATE_BOOL);

        return [
            'weekday' => (int) $day['weekday'],
            'is_open' => $isOpen,
            'opening_time' => $isOpen ? $day['opening_time'] : null,
            'closing_time' => $isOpen ? $day['closing_time'] : null,
        ];
    }
}
