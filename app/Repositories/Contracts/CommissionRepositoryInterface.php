<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Commission;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface CommissionRepositoryInterface
{
    public function paginate(?string $professionalId = null, ?string $period = null): LengthAwarePaginator;

    /**
     * Conjunto filtrado inteiro, sem paginar — a exportação descreve o período
     * completo, e não a página que a tela está mostrando.
     *
     * @return Collection<int, Commission>
     */
    public function allForPeriod(?string $professionalId = null, ?string $period = null): Collection;

    /**
     * @return array{commissions_count: int, total_amount: float, open_count: int, last_paid_at: ?string}
     */
    public function aggregate(?string $professionalId = null, ?string $period = null): array;

    public function findByAppointmentId(string $appointmentId): ?Commission;

    public function create(array $data): Commission;

    public function lockOpenForPeriod(string $clinicId, string $period): Collection;

    public function closeCommissions(Collection $commissions): void;

    /**
     * @return array{total: float, paid: float, open: float}
     */
    public function sumAmountsForPeriod(string $clinicId, string $period, ?string $professionalId = null): array;

    /**
     * @return array<string, float> professional_id => soma das comissões do período
     */
    public function sumAmountsByProfessionalForPeriod(string $clinicId, string $period): array;

    public function sumAmountForProfessionalStartingBetween(string $clinicId, string $professionalId, CarbonInterface $from, CarbonInterface $until): float;

    public function existsForPeriod(string $clinicId, string $period): bool;

    public function existsForClinic(string $clinicId): bool;
}
