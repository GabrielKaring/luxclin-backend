<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Enums\AppointmentStatus;
use App\Enums\ClinicResourceType;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Services\Clinic\ClinicProfile;
use App\Services\Resource\OccupancyService;
use App\Support\DayPeriod;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Indicadores da primeira tela de quem administra a clínica.
 *
 * Tudo é leitura agregada no banco: o painel abre uma vez por dia e não pode
 * carregar a agenda inteira para contar em memória.
 */
class DashboardService
{
    public function __construct(
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly RoomRepositoryInterface $rooms,
        private readonly EquipmentRepositoryInterface $equipment,
        private readonly ProcedureRepositoryInterface $procedures,
        private readonly ClinicProfile $clinic,
        private readonly OccupancyService $occupancy,
    ) {}

    /**
     * @return array{
     *     today: array{
     *         date: string,
     *         total: int,
     *         by_status: array<string, int>,
     *         comparison: array{date: string, total: int, by_status: array<string, int>, delta: int, delta_percent: int|null},
     *         occupancy: array{rate: int|null, busy_minutes: int, available_minutes: int, rooms: list<array{id: string, name: string, rate: int|null, busy_minutes: int}>},
     *         revenue: array{today: float, previous: float, delta_percent: int|null}|null
     *     },
     *     month: array{period: string, procedures_completed: int},
     *     inactive_resources: list<array{type: value-of<ClinicResourceType>, id: string, name: string}>
     * }
     */
    public function overview(User $actor): array
    {
        $clinicId = $actor->clinic_id;
        $timezone = $this->clinic->timezoneOf($clinicId);

        $day = DayPeriod::today($timezone);
        $yesterday = $day->previous();
        $month = $this->clinic->monthFor($clinicId, null);

        $today = $this->appointments->countByStatusBetween($clinicId, $day->start, $day->end());
        $previous = $this->appointments->countByStatusBetween($clinicId, $yesterday->start, $yesterday->end());
        $thisMonth = $this->appointments->countByStatusBetween($clinicId, $month->start, $month->end());

        $byStatus = AppointmentStatus::countsForAll($today);

        return [
            'today' => [
                'date' => $day->value,
                'total' => array_sum($byStatus),
                'by_status' => $byStatus,
                'comparison' => $this->comparison($byStatus, AppointmentStatus::countsForAll($previous), $yesterday),
                'occupancy' => $this->occupancy->forDay($actor->clinic, $day),
                'revenue' => $this->revenue($actor, $day, $yesterday),
            ],
            'month' => [
                'period' => $month->value,
                'procedures_completed' => $thisMonth[AppointmentStatus::Completed->value] ?? 0,
            ],
            'inactive_resources' => $this->inactiveResources($clinicId, $day),
        ];
    }

    /**
     * @return array{today: float, previous: float, delta_percent: int|null}|null
     */
    private function revenue(User $actor, DayPeriod $day, DayPeriod $yesterday): ?array
    {
        if (! $actor->can('financial.view-reports')) {
            return null;
        }

        $today = $this->appointments->sumCompletedPriceBetween($actor->clinic_id, $day->start, $day->end());
        $previous = $this->appointments->sumCompletedPriceBetween($actor->clinic_id, $yesterday->start, $yesterday->end());

        return [
            'today' => $today,
            'previous' => $previous,
            'delta_percent' => $previous === 0.0
                ? null
                : (int) round((($today - $previous) / $previous) * 100),
        ];
    }

    /**
     * @param  array<string, int>  $today
     * @param  array<string, int>  $previous
     * @return array{date: string, total: int, by_status: array<string, int>, delta: int, delta_percent: int|null}
     */
    private function comparison(array $today, array $previous, DayPeriod $day): array
    {
        $currentTotal = array_sum($today);
        $previousTotal = array_sum($previous);

        return [
            'date' => $day->value,
            'total' => $previousTotal,
            'by_status' => $previous,
            'delta' => $currentTotal - $previousTotal,
            'delta_percent' => $previousTotal === 0
                ? null
                : (int) round((($currentTotal - $previousTotal) / $previousTotal) * 100),
        ];
    }

    /**
     * Nem desativar nem excluir recurso cancelam o que já estava marcado: o
     * banner avisa que há atendimento à frente para sala fechada, equipamento
     * recolhido ou procedimento tirado do catálogo.
     *
     * @return list<array{type: value-of<ClinicResourceType>, id: string, name: string}>
     */
    private function inactiveResources(string $clinicId, DayPeriod $day): array
    {
        /** @var array<string, Collection<int, Model>> $found */
        $found = [
            ClinicResourceType::Room->value => $this->rooms->inactiveWithUpcomingAppointments($clinicId, $day->start),
            ClinicResourceType::Equipment->value => $this->equipment->inactiveWithUpcomingAppointments($clinicId, $day->start),
            ClinicResourceType::Procedure->value => $this->procedures->inactiveWithUpcomingAppointments($clinicId, $day->start),
        ];

        $resources = [];

        foreach ($found as $type => $models) {
            foreach ($models as $model) {
                $resources[] = [
                    'type' => $type,
                    'id' => $model->id,
                    'name' => $model->name,
                ];
            }
        }

        return $resources;
    }
}
