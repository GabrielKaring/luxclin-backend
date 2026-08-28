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
use App\Services\Financial\ClinicFinancialProfile;
use App\Support\DayPeriod;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Indicadores da primeira tela de quem administra a clínica.
 *
 * Só operação: faturamento não passa por aqui. Ele sai dos endpoints do módulo
 * financeiro, que já têm o gate de permissão próprio, e assim a resposta deste
 * painel tem uma forma só, igual para todo papel que alcança a rota.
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
        private readonly ClinicFinancialProfile $clinic,
    ) {}

    /**
     * @return array{
     *     today: array{date: string, total: int, by_status: array<string, int>},
     *     month: array{period: string, procedures_completed: int},
     *     inactive_resources: list<array{type: value-of<ClinicResourceType>, id: string, name: string}>
     * }
     */
    public function overview(User $actor): array
    {
        $clinicId = $actor->clinic_id;
        $timezone = $this->clinic->timezoneOf($clinicId);

        $day = DayPeriod::today($timezone);
        $month = $this->clinic->monthFor($clinicId, null);

        $today = $this->appointments->countByStatusBetween($clinicId, $day->start, $day->end());
        $thisMonth = $this->appointments->countByStatusBetween($clinicId, $month->start, $month->end());

        $byStatus = [];

        foreach (AppointmentStatus::values() as $status) {
            $byStatus[$status] = $today[$status] ?? 0;
        }

        return [
            'today' => [
                'date' => $day->value,
                'total' => array_sum($byStatus),
                'by_status' => $byStatus,
            ],
            'month' => [
                'period' => $month->value,
                'procedures_completed' => $thisMonth[AppointmentStatus::Completed->value] ?? 0,
            ],
            'inactive_resources' => $this->inactiveResources($clinicId, $day),
        ];
    }

    /**
     * Desativar recurso não cancela o que já estava marcado: o banner avisa que
     * há atendimento à frente para sala fechada, equipamento recolhido ou
     * procedimento tirado do catálogo.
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
