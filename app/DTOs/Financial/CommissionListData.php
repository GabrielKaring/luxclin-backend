<?php

declare(strict_types=1);

namespace App\DTOs\Financial;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Extrato de comissões: a página pedida e os totais do período inteiro. Os dois
 * andam juntos porque descrevem o mesmo conjunto filtrado — separá-los faria o
 * controller reaplicar a regra de quem enxerga o quê.
 */
readonly class CommissionListData
{
    /**
     * @param  array{period: string, total_amount: float, commissions_count: int, period_status: string, paid_at: ?string, uses_commission: bool}  $totals
     */
    public function __construct(
        public LengthAwarePaginator $commissions,
        public array $totals,
    ) {}
}
