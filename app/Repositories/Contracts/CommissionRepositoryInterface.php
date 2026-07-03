<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Commission;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface CommissionRepositoryInterface
{
    public function paginate(?string $professionalId = null, ?string $period = null): LengthAwarePaginator;

    public function findByAppointmentId(string $appointmentId): ?Commission;

    public function create(array $data): Commission;

    public function isPeriodClosed(string $clinicId, string $period): bool;

    public function getOpenForPeriod(string $clinicId, string $period): Collection;

    public function closeCommissions(Collection $commissions): void;

    public function getDataForSummary(string $clinicId, string $period): Collection;
}
