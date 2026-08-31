<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\DTOs\Dashboard\ProfessionalDashboardData;
use App\Enums\AppointmentStatus;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Services\Clinic\ClinicProfile;
use App\Support\DayPeriod;
use Carbon\CarbonImmutable;

/**
 * Indicadores da primeira tela de quem atende.
 *
 * De quem são os números não vem da borda: é sempre o próprio usuário
 * autenticado, dentro da clínica dele. Aceitar profissional por parâmetro
 * transformaria o painel em consulta à agenda alheia.
 *
 * Sem faturamento, pelo mesmo motivo do painel administrativo: dinheiro sai dos
 * endpoints do módulo financeiro, que têm gate de permissão próprio, e assim
 * esta resposta tem uma forma só, igual para todo profissional que a alcança.
 */
class ProfessionalDashboardService
{
    private const UPCOMING_LIMIT = 5;

    public function __construct(
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly ClinicProfile $clinic,
    ) {}

    public function overview(User $actor): ProfessionalDashboardData
    {
        $clinicId = $actor->clinic_id;
        $timezone = $this->clinic->timezoneOf($clinicId);

        $day = DayPeriod::today($timezone);
        $month = $this->clinic->monthFor($clinicId, null);

        $today = AppointmentStatus::countsForAll(
            $this->appointments->countByStatusBetween($clinicId, $day->start, $day->end(), $actor->id)
        );
        $thisMonth = $this->appointments->countByStatusBetween($clinicId, $month->start, $month->end(), $actor->id);

        return new ProfessionalDashboardData(
            date: $day->value,
            todayTotal: array_sum($today),
            countsByStatus: $today,
            upcoming: $this->appointments->upcomingOpenForProfessional(
                $clinicId,
                $actor->id,
                CarbonImmutable::now('UTC'),
                self::UPCOMING_LIMIT,
            ),
            period: $month->value,
            proceduresCompleted: $thisMonth[AppointmentStatus::Completed->value] ?? 0,
        );
    }
}
