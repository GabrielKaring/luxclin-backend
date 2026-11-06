<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Enums\AppointmentStatus;
use App\Enums\ClinicResourceType;
use App\Enums\PermissionName;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\ConflictBlockedEventRepositoryInterface;
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Services\Clinic\ClinicProfile;
use App\Services\Resource\OccupancyService;
use App\Support\DayPeriod;
use App\Support\Delta;
use App\Support\Money;
use App\Support\MonthPeriod;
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
        private readonly ConflictBlockedEventRepositoryInterface $conflictsBlocked,
    ) {}

    /**
     * @return array{
     *     today: array{
     *         date: string,
     *         total: int,
     *         by_status: array<string, int>,
     *         comparison: array{date: string, total: int, by_status: array<string, int>, delta: int, delta_percent: int|null},
     *         occupancy: array{rate: int|null, busy_minutes: int, available_minutes: int, rooms: list<array{id: string, name: string, rate: int|null, busy_minutes: int}>, comparison: array{date: string, rate: int|null, delta_points: int|null}},
     *         revenue: array{today: string, previous: string, delta_percent: int|null}|null
     *     },
     *     month: array{period: string, procedures_completed: int, comparison: array{period: string, procedures_completed: int, delta_percent: int|null}, conflicts_blocked: int, no_show: array{count: int, amount: string|null, comparison: array{period: string, count: int, amount: string|null, delta_percent: int|null}}},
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
                'occupancy' => $this->occupancy($actor, $day, $yesterday),
                'revenue' => $this->revenue($actor, $day, $yesterday),
            ],
            'month' => [
                'period' => $month->value,
                'procedures_completed' => $thisMonth[AppointmentStatus::Completed->value] ?? 0,
                'comparison' => $this->monthComparison($clinicId, $month, $day),
                'conflicts_blocked' => $this->conflictsBlocked->countDistinctBetween($clinicId, $month->start, $month->end()),
                'no_show' => $this->noShow($actor, $month, $day),
            ],
            'inactive_resources' => $this->inactiveResources($clinicId, $day),
        ];
    }

    /**
     * @return array{today: string, previous: string, delta_percent: int|null}|null
     */
    private function revenue(User $actor, DayPeriod $day, DayPeriod $yesterday): ?array
    {
        if (! $actor->can('financial.view-reports')) {
            return null;
        }

        $today = $this->appointments->sumCompletedPriceBetween($actor->clinic_id, $day->start, $day->end());
        $previous = $this->appointments->sumCompletedPriceBetween($actor->clinic_id, $yesterday->start, $yesterday->end());

        return [
            'today' => Money::decimal($today),
            'previous' => Money::decimal($previous),
            'delta_percent' => Delta::percent($today, $previous),
        ];
    }

    /**
     * @return array{rate: int|null, busy_minutes: int, available_minutes: int, rooms: list<array{id: string, name: string, rate: int|null, busy_minutes: int}>, comparison: array{date: string, rate: int|null, delta_points: int|null}}
     */
    private function occupancy(User $actor, DayPeriod $day, DayPeriod $yesterday): array
    {
        $today = $this->occupancy->forDay($actor->clinic, $day);
        $previousRate = $this->occupancy->forDay($actor->clinic, $yesterday)['rate'];

        return [
            ...$today,
            'comparison' => [
                'date' => $yesterday->value,
                'rate' => $previousRate,
                'delta_points' => Delta::points($today['rate'], $previousRate),
            ],
        ];
    }

    /**
     * @return array{period: string, procedures_completed: int, delta_percent: int|null}
     */
    private function monthComparison(string $clinicId, MonthPeriod $month, DayPeriod $day): array
    {
        $previousMonth = $month->previous();
        $completed = AppointmentStatus::Completed->value;

        $current = $this->appointments->countByStatusBetween($clinicId, $month->start, $day->end())[$completed] ?? 0;
        $previous = $this->appointments->countByStatusBetween(
            $clinicId,
            $previousMonth->start,
            $previousMonth->endOfDay($day->dayOfMonth()),
        )[$completed] ?? 0;

        return [
            'period' => $previousMonth->value,
            'procedures_completed' => $previous,
            'delta_percent' => Delta::percent($current, $previous),
        ];
    }

    /**
     * @return array{count: int, amount: string|null, comparison: array{period: string, count: int, amount: string|null, delta_percent: int|null}}
     */
    private function noShow(User $actor, MonthPeriod $month, DayPeriod $day): array
    {
        $previousMonth = $month->previous();
        $seesAmount = $actor->can(PermissionName::FinancialViewReports->value);

        $current = $this->appointments->countAndSumPriceWithStatusBetween($actor->clinic_id, AppointmentStatus::NoShow, $month->start, $day->end());
        $previous = $this->appointments->countAndSumPriceWithStatusBetween(
            $actor->clinic_id,
            AppointmentStatus::NoShow,
            $previousMonth->start,
            $previousMonth->endOfDay($day->dayOfMonth()),
        );

        return [
            'count' => $current['count'],
            'amount' => $seesAmount ? Money::decimal($current['amount']) : null,
            'comparison' => [
                'period' => $previousMonth->value,
                'count' => $previous['count'],
                'amount' => $seesAmount ? Money::decimal($previous['amount']) : null,
                'delta_percent' => Delta::percent($current['count'], $previous['count']),
            ],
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
            'delta_percent' => Delta::percent($currentTotal, $previousTotal),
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
