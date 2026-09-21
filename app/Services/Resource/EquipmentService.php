<?php

declare(strict_types=1);

namespace App\Services\Resource;

use App\Models\Equipment;
use App\Models\User;
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

class EquipmentService
{
    public function __construct(
        private readonly EquipmentRepositoryInterface $equipment,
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
        return $this->equipment->update($equipment, [
            'name' => $name,
            'model' => $model,
            'serial_number' => $serialNumber,
            'room_id' => $roomId,
        ]);
    }

    public function deactivate(User $admin, Equipment $equipment): Equipment
    {
        return $this->equipment->deactivate($equipment);
    }

    public function activate(User $admin, Equipment $equipment): Equipment
    {
        return $this->equipment->activate($equipment);
    }

    public function delete(User $admin, Equipment $equipment): void
    {
        $this->equipment->delete($equipment);
    }
}
