<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Commission;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface CommissionRepositoryInterface
{
    public function paginate(?string $professionalId = null, ?string $period = null): LengthAwarePaginator;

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
}
