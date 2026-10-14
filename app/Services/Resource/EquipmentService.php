<?php

declare(strict_types=1);

namespace App\Services\Resource;

use App\Enums\ClinicResourceType;
use App\Enums\EquipmentOccupancyStatus;
use App\Models\Equipment;
use App\Models\User;
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Services\Clinic\ClinicProfile;
use App\Support\DayPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class EquipmentService
{
    public function __construct(
        private readonly EquipmentRepositoryInterface $equipment,
        private readonly RoomRepositoryInterface $rooms,
        private readonly OccupancyService $occupancy,
        private readonly MaintenanceService $maintenance,
        private readonly ClinicProfile $clinic,
    ) {}

    public function list(User $admin, ?string $search = null): LengthAwarePaginator
    {
        return $this->equipment->list($admin->clinic_id, $search);
    }

    /**
     * @return Collection<int, Equipment>
     */
    public function listForLookup(User $admin): Collection
    {
        return $this->equipment->lookup($admin->clinic_id);
    }

    /**
     * @return array{
     *     date: string,
     *     rate: int|null,
     *     busy_minutes: int,
     *     available_minutes: int,
     *     maintenance_upcoming: int,
     *     equipment: list<array{id: string, name: string, room: array{id: string, name: string}|null, is_active: bool, status: EquipmentOccupancyStatus, rate: int|null, busy_minutes: int, in_use: array{appointment_id: string, client_name: string, professional_name: string, ends_at: string}|null, maintenance: array{window_id: string, ends_at: string, notes: string|null}|null}>
     * }
     */
    public function occupancyToday(User $admin): array
    {
        $day = DayPeriod::today($this->clinic->timezoneOf($admin->clinic_id));

        $now = CarbonImmutable::now();

        $occupancy = $this->occupancy->equipmentForDay($admin->clinic, $day);
        $running = $this->occupancy->equipmentInUseAt($admin->clinic, $now);
        $parked = $this->maintenance->activeByResourceAt($admin, $now, ClinicResourceType::Equipment);

        return [
            'date' => $day->value,
            'rate' => $occupancy['rate'],
            'busy_minutes' => $occupancy['busy_minutes'],
            'available_minutes' => $occupancy['available_minutes'],
            'maintenance_upcoming' => $this->maintenance->upcomingCount($admin, ClinicResourceType::Equipment),
            'equipment' => array_map(
                function (array $item) use ($running, $parked): array {
                    $inUse = $running[$item['id']] ?? null;
                    $maintenance = $parked[$item['id']] ?? null;

                    return [
                        'id' => $item['id'],
                        'name' => $item['name'],
                        'room' => $item['room'],
                        'is_active' => $item['is_active'],
                        'status' => $this->statusOf($item['is_active'], $maintenance !== null, $inUse !== null),
                        'rate' => $item['rate'],
                        'busy_minutes' => $item['busy_minutes'],
                        'in_use' => $inUse,
                        'maintenance' => $maintenance,
                    ];
                },
                $occupancy['equipment'],
            ),
        ];
    }

    public function create(
        User $admin,
        string $name,
        ?string $model,
        ?string $serialNumber,
        ?string $roomId,
    ): Equipment {
        return $this->equipment->create([
            'clinic_id' => $admin->clinic_id,
            'name' => $name,
            'model' => $model,
            'serial_number' => $serialNumber,
            'room_id' => $roomId,
        ]);
    }

    public function update(
        User $admin,
        Equipment $equipment,
        string $name,
        ?string $model,
        ?string $serialNumber,
        ?string $roomId,
    ): Equipment {
        return DB::transaction(function () use ($equipment, $name, $model, $serialNumber, $roomId): Equipment {
            return $this->equipment->update($this->lockCurrentAndNewRooms($equipment, $roomId), [
                'name' => $name,
                'model' => $model,
                'serial_number' => $serialNumber,
                'room_id' => $roomId,
            ]);
        });
    }

    public function deactivate(Equipment $equipment): Equipment
    {
        return $this->equipment->deactivate($equipment);
    }

    public function activate(Equipment $equipment): Equipment
    {
        return $this->equipment->activate($equipment);
    }

    public function delete(Equipment $equipment): void
    {
        $this->equipment->delete($equipment);
    }

    private function lockCurrentAndNewRooms(Equipment $equipment, ?string $roomId): Equipment
    {
        $beforeLock = $this->reload($equipment);

        do {
            DB::beginTransaction();
            $roomUnchanged = false;

            try {
                $this->rooms->lockForUpdate(array_values(array_filter([$beforeLock->room_id, $roomId])));

                $afterLock = $this->reload($equipment);
                $roomUnchanged = $afterLock->room_id === $beforeLock->room_id;
            } finally {
                if ($roomUnchanged) {
                    DB::commit();
                } else {
                    DB::rollBack();
                }
            }

            $beforeLock = $afterLock;
        } while (! $roomUnchanged);

        return $afterLock;
    }

    private function statusOf(bool $isActive, bool $inMaintenance, bool $inUse): EquipmentOccupancyStatus
    {
        if (! $isActive) {
            return EquipmentOccupancyStatus::Inactive;
        }

        if ($inMaintenance) {
            return EquipmentOccupancyStatus::Maintenance;
        }

        return $inUse ? EquipmentOccupancyStatus::InUse : EquipmentOccupancyStatus::Free;
    }

    private function reload(Equipment $equipment): Equipment
    {
        return $this->equipment->findForClinic($equipment->clinic_id, $equipment->id)
            ?? throw new ModelNotFoundException;
    }
}
