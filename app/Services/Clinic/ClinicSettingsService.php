<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Enums\Weekday;
use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\ClinicBusinessHourRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ClinicSettingsService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicBusinessHourRepositoryInterface $businessHours,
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
     * @param  array<string, mixed>  $data
     *
     * @throws ModelNotFoundException
     */
    public function update(User $actor, array $data): Clinic
    {
        $clinic = $this->clinic($actor);
        $schedule = $data['business_hours'] ?? null;

        unset($data['business_hours']);

        return DB::transaction(function () use ($clinic, $data, $schedule): Clinic {
            if ($schedule !== null) {
                $this->businessHours->syncForClinic($clinic->id, array_map(
                    fn (array $day): array => $this->dayToRow($day),
                    $schedule,
                ));
            } elseif (isset($data['opening_time'], $data['closing_time'])) {
                $this->businessHours->applyWindowForClinic($clinic->id, $data['opening_time'], $data['closing_time']);
            }

            return $this->withSchedule($this->clinics->update($clinic, $data));
        });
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
     * @throws RuntimeException
     */
    private function withSchedule(Clinic $clinic): Clinic
    {
        $schedule = $this->businessHours->forClinic($clinic->id)->sortKeys()->values();

        if ($schedule->count() !== count(Weekday::cases())) {
            throw new RuntimeException("Grade semanal incompleta na clínica: {$clinic->id}.");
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
