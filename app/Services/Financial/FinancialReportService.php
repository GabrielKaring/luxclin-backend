<?php

declare(strict_types=1);

namespace App\Services\Financial;

use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Support\MonthPeriod;

class FinancialReportService
{
    public function __construct(
        private readonly AppointmentRepositoryInterface $appointments,
    ) {}

    /**
     * Faturamento por dia do período, com a série completa: dia sem
     * atendimento concluído vale zero, e não vira lacuna no eixo do gráfico.
     *
     * @return list<array{date: string, revenue: float}>
     */
    public function getDailyRevenue(string $clinicId, ?string $period = null, ?string $professionalId = null): array
    {
        $month = MonthPeriod::fromValue($period);

        $revenueByDay = $this->appointments->sumCompletedPriceByDayBetween(
            $clinicId,
            $month->start,
            $month->end(),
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
}
