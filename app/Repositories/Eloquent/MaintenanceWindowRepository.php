<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\MaintenanceWindow;
use App\Repositories\Contracts\MaintenanceWindowRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

class MaintenanceWindowRepository implements MaintenanceWindowRepositoryInterface
{
    public function list(string $clinicId): LengthAwarePaginator
    {
        $now = now();

        return MaintenanceWindow::query()
            ->where('clinic_id', $clinicId)
            ->with('maintainable')
            ->orderByRaw('CASE WHEN ends_at > ? THEN 0 ELSE 1 END', [$now])
            ->orderByRaw('CASE WHEN ends_at > ? THEN starts_at END ASC', [$now])
            ->orderByRaw('CASE WHEN ends_at <= ? THEN ends_at END DESC', [$now])
            ->paginate(15);
    }

    public function startingBetween(string $clinicId, CarbonInterface $from, CarbonInterface $to, ?string $maintainableType = null): Collection
    {
        return MaintenanceWindow::query()
            ->where('clinic_id', $clinicId)
            ->when($maintainableType, fn ($q) => $q->where('maintainable_type', $maintainableType))
            ->where('starts_at', '>=', $from)
            ->where('starts_at', '<', $to)
            ->with('maintainable')
            ->orderBy('starts_at')
            ->get();
    }

    public function activeAt(string $clinicId, CarbonInterface $moment, ?string $maintainableType = null): Collection
    {
        return MaintenanceWindow::query()
            ->where('clinic_id', $clinicId)
            ->when($maintainableType, fn ($q) => $q->where('maintainable_type', $maintainableType))
            ->where('starts_at', '<=', $moment)
            ->where('ends_at', '>', $moment)
            ->get();
    }

    public function overlappingBetween(string $clinicId, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return MaintenanceWindow::query()
            ->where('clinic_id', $clinicId)
            ->overlapping($from, $to)
            ->get();
    }

    public function overlaps(
        string $clinicId,
        string $maintainableType,
        string $maintainableId,
        CarbonInterface $from,
        CarbonInterface $to,
    ): bool {
        return MaintenanceWindow::query()
            ->where('clinic_id', $clinicId)
            ->where('maintainable_type', $maintainableType)
            ->where('maintainable_id', $maintainableId)
            ->overlapping($from, $to)
            ->exists();
    }

    public function findForClinic(string $clinicId, string $id): ?MaintenanceWindow
    {
        return MaintenanceWindow::query()
            ->where('clinic_id', $clinicId)
            ->whereKey($id)
            ->first();
    }

    public function create(array $data): MaintenanceWindow
    {
        return MaintenanceWindow::create($data)->fresh();
    }

    public function update(MaintenanceWindow $window, array $data): MaintenanceWindow
    {
        $window->update($data);

        return $window->fresh();
    }

    public function delete(MaintenanceWindow $window): void
    {
        $window->delete();
    }
}
