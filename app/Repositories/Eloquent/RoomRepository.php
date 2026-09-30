<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Room;
use App\Repositories\Concerns\ChecksExistsInClinic;
use App\Repositories\Concerns\ChecksUniqueNameInClinic;
use App\Repositories\Concerns\FindsActiveForClinic;
use App\Repositories\Concerns\FindsInactiveWithUpcomingAppointments;
use App\Repositories\Contracts\RoomRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

class RoomRepository implements RoomRepositoryInterface
{
    use ChecksExistsInClinic, ChecksUniqueNameInClinic, FindsActiveForClinic, FindsInactiveWithUpcomingAppointments;

    public function existsInClinic(string $id, string $clinicId): bool
    {
        return $this->existsInClinicIn(Room::class, $id, $clinicId);
    }

    public function nameExistsInClinic(string $name, string $clinicId, ?string $ignoreId = null): bool
    {
        return $this->nameExistsInClinicIn(Room::class, $name, $clinicId, $ignoreId);
    }

    public function list(string $clinicId, ?string $search = null): LengthAwarePaginator
    {
        return Room::query()
            ->where('clinic_id', $clinicId)
            ->when($search, fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%']))
            ->orderBy('name')
            ->paginate(15);
    }

    public function activeIds(string $clinicId): array
    {
        return Room::query()
            ->where('clinic_id', $clinicId)
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('id')
            ->all();
    }

    public function activeForClinic(string $clinicId): Collection
    {
        return Room::query()
            ->where('clinic_id', $clinicId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    public function findActiveForClinic(string $clinicId, string $id): ?Room
    {
        return $this->findActiveForClinicIn(Room::class, $clinicId, $id);
    }

    public function lockForUpdate(array $ids): void
    {
        Room::withTrashed()->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    public function create(array $data): Room
    {
        return Room::create($data)->fresh();
    }

    public function update(Room $room, array $data): Room
    {
        $room->update($data);

        return $room->fresh();
    }

    public function deactivate(Room $room): Room
    {
        $room->update(['is_active' => false]);

        return $room->fresh();
    }

    public function activate(Room $room): Room
    {
        $room->update(['is_active' => true]);

        return $room->fresh();
    }

    public function delete(Room $room): void
    {
        $room->delete();
    }

    public function inactiveWithUpcomingAppointments(string $clinicId, CarbonInterface $moment): Collection
    {
        return $this->inactiveWithUpcomingAppointmentsIn(Room::class, 'room_id', $clinicId, $moment);
    }
}
