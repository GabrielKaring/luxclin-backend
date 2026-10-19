<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\MaintenanceWindow;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

interface MaintenanceWindowRepositoryInterface
{
    public function list(string $clinicId): LengthAwarePaginator;

    /**
     * @param  class-string|null  $maintainableType  nulo traz as janelas de sala e de equipamento
     * @return Collection<int, MaintenanceWindow>
     */
    public function startingBetween(string $clinicId, CarbonInterface $from, CarbonInterface $to, ?string $maintainableType = null): Collection;

    /**
     * @param  class-string|null  $maintainableType  nulo traz as janelas de sala e de equipamento
     * @return Collection<int, MaintenanceWindow>
     */
    public function activeAt(string $clinicId, CarbonInterface $moment, ?string $maintainableType = null): Collection;

    /**
     * Janelas da clínica, de sala ou de equipamento, que se sobrepõem a [from, to).
     *
     * @return Collection<int, MaintenanceWindow>
     */
    public function overlappingBetween(string $clinicId, CarbonInterface $from, CarbonInterface $to): Collection;

    /**
     * @param  class-string  $maintainableType
     */
    public function overlaps(
        string $clinicId,
        string $maintainableType,
        string $maintainableId,
        CarbonInterface $from,
        CarbonInterface $to,
    ): bool;

    public function findForClinic(string $clinicId, string $id): ?MaintenanceWindow;

    public function create(array $data): MaintenanceWindow;

    public function update(MaintenanceWindow $window, array $data): MaintenanceWindow;

    public function delete(MaintenanceWindow $window): void;
}
