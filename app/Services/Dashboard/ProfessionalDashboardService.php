<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\DTOs\Dashboard\ProfessionalDashboardData;
use App\Enums\AppointmentStatus;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Services\Clinic\ClinicProfile;
use App\Services\Financial\CommissionService;
use App\Support\DayPeriod;
use Carbon\CarbonImmutable;

/**
 * Indicadores da primeira tela de quem atende.
 *
 * De quem são os números não vem da borda: é sempre o próprio usuário
 * autenticado, dentro da clínica dele. Aceitar profissional por parâmetro
 * transformaria o painel em consulta à agenda alheia.
 *
 * Os únicos valores em dinheiro são a comissão do dia e a do mês de quem chama,
 * decididas pelo CommissionService: nulas quando a clínica não usa comissão,
 * quando o plano não tem o módulo financeiro ou quando quem chama não tem
 * financial.view-own-commissions.
 */
class ProfessionalDashboardService
{
    private const UPCOMING_LIMIT = 5;

    public function __construct(
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly ClinicProfile $clinic,
        private readonly CommissionService $commissions,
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
            commissionAmount: $this->commissions->ownAmountOn($actor, $day),
            upcoming: $this->appointments->upcomingOpenForProfessional(
                $clinicId,
                $actor->id,
                CarbonImmutable::now('UTC'),
                self::UPCOMING_LIMIT,
            ),
            period: $month->value,
            proceduresCompleted: $thisMonth[AppointmentStatus::Completed->value] ?? 0,
            monthCommissionAmount: $this->commissions->ownAmountForPeriod($actor, $month),
        );
    }
}
