<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Procedure;
use App\Repositories\Concerns\FindsActiveForClinic;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

class ProcedureRepository implements ProcedureRepositoryInterface
{
    use FindsActiveForClinic;

    public function list(string $clinicId, ?string $search = null, ?bool $active = null): LengthAwarePaginator
    {
        return Procedure::query()
            ->where('clinic_id', $clinicId)
            ->with('equipment')
            ->when($search, fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%']))
            ->when($active !== null, fn ($q) => $q->where('is_active', $active))
            ->orderBy('name')
            ->paginate(15);
    }

    public function create(array $data, array $equipmentIds): Procedure
    {
        $procedure = Procedure::create($data);
        $procedure->equipment()->sync($equipmentIds);

        return $procedure->fresh(['equipment']);
    }

    public function update(Procedure $procedure, array $data, array $equipmentIds): Procedure
    {
        $procedure->update($data);
        $procedure->equipment()->sync($equipmentIds);

        return $procedure->load('equipment');
    }

    public function deactivate(Procedure $procedure): Procedure
    {
        $procedure->update(['is_active' => false]);

        return $procedure->load('equipment');
    }

    public function findActiveForClinic(string $clinicId, string $id): ?Procedure
    {
        return $this->findActiveForClinicIn(Procedure::class, $clinicId, $id);
    }

    public function activeProfessionals(Procedure $procedure): Collection
    {
        return $procedure->professionals()
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }
}
