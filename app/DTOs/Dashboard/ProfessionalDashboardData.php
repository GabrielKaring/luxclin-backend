<?php

declare(strict_types=1);

namespace App\DTOs\Dashboard;

use App\Models\Appointment;
use Illuminate\Support\Collection;

/**
 * Indicadores da primeira tela de quem atende: o dia dele, o que vem a seguir e
 * o que ele fechou no mês, com a comissão do dia e a do mês quando ele pode
 * vê-las.
 *
 * Os três blocos viajam juntos porque descrevem o mesmo profissional na mesma
 * clínica. Separá-los faria a borda decidir de novo de quem são os números, que
 * é exatamente a decisão que não pode ser repetida.
 */
readonly class ProfessionalDashboardData
{
    /**
     * @param  array<string, int>  $countsByStatus
     * @param  Collection<int, Appointment>  $upcoming
     */
    public function __construct(
        public string $date,
        public int $todayTotal,
        public array $countsByStatus,
        public ?string $commissionAmount,
        public Collection $upcoming,
        public string $period,
        public int $proceduresCompleted,
        public ?string $monthCommissionAmount,
    ) {}
}
