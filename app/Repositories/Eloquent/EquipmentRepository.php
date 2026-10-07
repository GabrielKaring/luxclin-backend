<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Equipment;
use App\Repositories\Concerns\ChecksExistsInClinic;
use App\Repositories\Concerns\ChecksUniqueNameInClinic;
use App\Repositories\Concerns\FindsInactiveWithUpcomingAppointments;
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

class EquipmentRepository implements EquipmentRepositoryInterface
{
    use ChecksExistsInClinic, ChecksUniqueNameInClinic, FindsInactiveWithUpcomingAppointments;

    public function existsInClinic(string $id, string $clinicId): bool
    {
        return $this->existsInClinicIn(Equipment::class, $id, $clinicId);
    }

    public function nameExistsInClinic(string $name, string $clinicId, ?string $ignoreId = null): bool
    {
        return $this->nameExistsInClinicIn(Equipment::class, $name, $clinicId, $ignoreId);
    }

    public function list(string $clinicId, ?string $search = null): LengthAwarePaginator
    {
        return Equipment::query()
            ->where('clinic_id', $clinicId)
            ->with('room')
            ->when($search, fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%']))
            ->orderBy('name')
            ->paginate(15);
    }

    public function lookup(string $clinicId): Collection
    {
        return Equipment::query()
            ->where('clinic_id', $clinicId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    public function findForClinic(string $clinicId, string $id): ?Equipment
    {
        return Equipment::query()
            ->where('clinic_id', $clinicId)
            ->find($id);
    }

    public function findManyForClinic(string $clinicId, array $ids): Collection
    {
        return Equipment::query()
            ->where('clinic_id', $clinicId)
            ->whereKey($ids)
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    public function lockForUpdate(array $ids): void
    {
        Equipment::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    public function create(array $data): Equipment
    {
        return Equipment::create($data)->fresh(['room']);
    }

    public function update(Equipment $equipment, array $data): Equipment
    {
        $equipment->update($data);

        return $equipment->fresh(['room']);
    }

    public function deactivate(Equipment $equipment): Equipment
    {
        $equipment->update(['is_active' => false]);

        return $equipment->fresh(['room']);
    }

    public function activate(Equipment $equipment): Equipment
    {
        $equipment->update(['is_active' => true]);

        return $equipment->fresh(['room']);
    }

    public function delete(Equipment $equipment): void
    {
        $equipment->delete();
    }

    public function inactiveWithUpcomingAppointments(string $clinicId, CarbonInterface $moment): Collection
    {
        return $this->inactiveWithUpcomingAppointmentsIn(Equipment::class, 'equipment_id', $clinicId, $moment);
    }
}
