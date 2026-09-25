<?php

declare(strict_types=1);

namespace App\Services\Financial;

use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Services\Clinic\ClinicProfile;

class FinancialReportService
{
    public function __construct(
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly ClinicProfile $clinic,
    ) {}

    /**
     * Faturamento por dia do período, com a série completa: dia sem
     * atendimento concluído vale zero, e não vira lacuna no eixo do gráfico.
     *
     * @return list<array{date: string, revenue: float}>
     */
    public function getDailyRevenue(string $clinicId, ?string $period = null, ?string $professionalId = null): array
    {
        $month = $this->clinic->monthFor($clinicId, $period);

        $revenueByDay = $this->appointments->sumCompletedPriceByDayBetween(
            $clinicId,
            $month->start,
            $month->end(),
            $month->timezone,
            $professionalId,
        );

        return array_map(
            fn (string $day): array => [
                'date' => $day,
                'revenue' => $revenueByDay[$day] ?? 0.0,
            ],
            $month->days(),
        );
    }

    /**
     * Faturamento por procedimento no período, do maior para o menor. Agrupar
     * a cauda em "outros" é decisão de apresentação: aqui vai a lista inteira.
     *
     * @return list<array{procedure_id: string, name: string, category: string|null, is_deleted: bool, revenue: float, appointments_count: int}>
     */
    public function getRevenueByProcedure(string $clinicId, ?string $period = null, ?string $professionalId = null): array
    {
        $month = $this->clinic->monthFor($clinicId, $period);

        return $this->appointments->sumCompletedPriceByProcedureBetween(
            $clinicId,
            $month->start,
            $month->end(),
            $professionalId,
        );
    }
}
