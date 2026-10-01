<?php

declare(strict_types=1);

namespace App\Services\Resource;

use App\Models\Equipment;
use App\Models\User;
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class EquipmentService
{
    public function __construct(
        private readonly EquipmentRepositoryInterface $equipment,
        private readonly RoomRepositoryInterface $rooms,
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

    private function reload(Equipment $equipment): Equipment
    {
        return $this->equipment->findForClinic($equipment->clinic_id, $equipment->id)
            ?? throw new ModelNotFoundException;
    }
}
