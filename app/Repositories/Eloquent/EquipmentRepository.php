<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Equipment;
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use Illuminate\Pagination\LengthAwarePaginator;

class EquipmentRepository implements EquipmentRepositoryInterface
{
    public function list(string $clinicId, ?string $search = null): LengthAwarePaginator
    {
        return Equipment::query()
            ->with('room')
            ->when($search, fn ($q) => $q->where('name', 'ilike', "%{$search}%"))
            ->orderBy('name')
            ->paginate(15);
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
}
