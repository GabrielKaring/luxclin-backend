<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Enums\AppointmentStatus;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Services\Financial\ClinicFinancialProfile;
use App\Support\DayPeriod;

/**
 * Indicadores da primeira tela de quem administra a clínica.
 *
 * Tudo aqui é leitura agregada no banco: o painel abre uma vez por dia e não
 * pode carregar a agenda inteira para contar em memória.
 */
class DashboardService
{
    public function __construct(
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly ClinicFinancialProfile $clinic,
    ) {}

    /**
     * @return array{today: array{date: string, total: int, by_status: array<string, int>}}
     */
    public function overview(User $actor): array
    {
        $day = DayPeriod::today($this->clinic->timezoneOf($actor->clinic_id));

        $counted = $this->appointments->countByStatusBetween(
            $actor->clinic_id,
            $day->start,
            $day->end(),
        );

        $byStatus = [];

        foreach (AppointmentStatus::values() as $status) {
            $byStatus[$status] = $counted[$status] ?? 0;
        }

        return [
            'today' => [
                'date' => $day->value,
                'total' => array_sum($byStatus),
                'by_status' => $byStatus,
            ],
        ];
    }
}
