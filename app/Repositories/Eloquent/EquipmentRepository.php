<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\AppointmentStatus;
use App\Models\Equipment;
use App\Repositories\Concerns\ChecksExistsInClinic;
use App\Repositories\Concerns\ChecksUniqueNameInClinic;
use App\Repositories\Concerns\FindsInactiveWithUpcomingAppointments;
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use App\Support\LikePattern;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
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
            ->withCount($this->sessionCount())
            ->when($search, fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', [LikePattern::contains(mb_strtolower($search))]))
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

    public function listWithRoom(string $clinicId): Collection
    {
        return Equipment::query()
            ->where('clinic_id', $clinicId)
            ->with('room')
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
        return $this->freshForListing(Equipment::create($data));
    }

    public function update(Equipment $equipment, array $data): Equipment
    {
        $equipment->update($data);

        return $this->freshForListing($equipment);
    }

    public function deactivate(Equipment $equipment): Equipment
    {
        $equipment->update(['is_active' => false]);

        return $this->freshForListing($equipment);
    }

    public function activate(Equipment $equipment): Equipment
    {
        $equipment->update(['is_active' => true]);

        return $this->freshForListing($equipment);
    }

    public function delete(Equipment $equipment): void
    {
        $equipment->delete();
    }

    public function inactiveWithUpcomingAppointments(string $clinicId, CarbonInterface $moment): Collection
    {
        return $this->inactiveWithUpcomingAppointmentsIn(Equipment::class, 'equipment_id', $clinicId, $moment, 'appointment_equipment');
    }

    private function freshForListing(Equipment $equipment): Equipment
    {
        return $equipment->fresh(['room'])->loadCount($this->sessionCount());
    }

    /**
     * Sessões realizadas com o equipamento: só o atendimento concluído conta.
     *
     * @return array<string, Closure>
     */
    private function sessionCount(): array
    {
        return [
            'appointments as sessions_count' => fn (Builder $appointments) => $appointments
                ->where('appointments.status', AppointmentStatus::Completed),
        ];
    }
}
