<?php

declare(strict_types=1);

namespace App\DTOs\Financial;

use App\Enums\CommissionType;
use App\Support\MonthPeriod;
use Carbon\CarbonImmutable;

readonly class FinancialReport
{
    /**
     * @param  MonthPeriod  $month  competência, no fuso da clínica
     * @param  string  $professional  rótulo do filtro de profissional para o cabeçalho
     * @param  bool  $tracksCommission  decide entre o extrato de comissões e a lista de atendimentos
     * @param  array{period: string, gross_revenue: float, total_commissions: float, paid_commissions: float, open_commissions: float, net_profit: float, uses_commission: bool}  $summary
     * @param  list<array{date: ?CarbonImmutable, procedure: ?string, professional: ?string, price: float, commission_type: CommissionType, commission_value: float, amount: float}>  $commissions  vazio fora do mês que trata comissão
     * @param  list<array{date: ?CarbonImmutable, procedure: ?string, professional: ?string, price: float}>  $appointments  vazio no mês que trata comissão
     * @param  list<array{date: CarbonImmutable, revenue: float}>  $dailyRevenue  vazio no período sem movimento
     * @param  list<array{name: ?string, revenue: float, appointments_count: int}>  $procedures
     */
    public function __construct(
        public MonthPeriod $month,
        public string $professional,
        public bool $hasMovement,
        public bool $tracksCommission,
        public array $summary,
        public array $commissions,
        public array $appointments,
        public array $dailyRevenue,
        public array $procedures,
    ) {}
}
