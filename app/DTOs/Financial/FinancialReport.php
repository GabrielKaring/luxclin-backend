<?php

declare(strict_types=1);

namespace App\DTOs\Financial;

use App\Support\MonthPeriod;
use Carbon\CarbonImmutable;

readonly class FinancialReport
{
    /**
     * @param  array{gross_revenue: float, total_commissions: float, paid_commissions: float, open_commissions: float, net_profit: float}  $summary
     * @param  list<array{date: ?CarbonImmutable, procedure: ?string, professional: ?string, price: float}>  $appointments  vazio na clínica com comissão
     * @param  list<array{date: CarbonImmutable, revenue: float}>  $dailyRevenue  vazio no período sem movimento
     * @param  list<array{name: ?string, revenue: float, appointments_count: int}>  $procedures
     */
    public function __construct(
        public MonthPeriod $month,
        public string $professional,
        public bool $hasMovement,
        public bool $usesCommission,
        public array $summary,
        public array $appointments,
        public array $dailyRevenue,
        public array $procedures,
    ) {}
}
