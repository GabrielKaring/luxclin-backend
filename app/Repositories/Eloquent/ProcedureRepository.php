<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Procedure;
use App\Repositories\Concerns\ChecksExistsInClinic;
use App\Repositories\Concerns\ChecksUniqueNameInClinic;
use App\Repositories\Concerns\FindsActiveForClinic;
use App\Repositories\Concerns\FindsInactiveWithUpcomingAppointments;
use App\Repositories\Concerns\QueriesProfessionalsInClinic;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Support\LikePattern;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class ProcedureRepository implements ProcedureRepositoryInterface
{
    use ChecksExistsInClinic, ChecksUniqueNameInClinic, FindsActiveForClinic, FindsInactiveWithUpcomingAppointments, QueriesProfessionalsInClinic;

    public function existsInClinic(string $id, string $clinicId): bool
    {
        return $this->existsInClinicIn(Procedure::class, $id, $clinicId);
    }

    public function nameExistsInClinic(string $name, string $clinicId, ?string $ignoreId = null): bool
    {
        return $this->nameExistsInClinicIn(Procedure::class, $name, $clinicId, $ignoreId);
    }

    /**
     * Vínculos que acompanham o procedimento nas respostas do CRUD.
     *
     * @var list<string>
     */
    private const RELATIONS = ['equipment', 'professionals'];

    public function list(string $clinicId, int $perPage, ?string $search = null, ?bool $active = null): LengthAwarePaginator
    {
        return Procedure::query()
            ->where('clinic_id', $clinicId)
            ->with(self::RELATIONS)
            ->when($search, fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', [LikePattern::contains(mb_strtolower($search))]))
            ->when($active !== null, fn ($q) => $q->where('is_active', $active))
            ->orderBy('name')
            ->paginate($perPage);
    }

    /**
     * @param  list<string>  $ids
     * @return Collection<int, Procedure>
     */
    public function findManyForClinic(string $clinicId, array $ids): Collection
    {
        $ids = array_values(array_filter($ids, Str::isUuid(...)));

        if ($ids === []) {
            return new Collection;
        }

        return Procedure::query()
            ->where('clinic_id', $clinicId)
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->get();
    }

    public function create(array $data, array $equipmentIds, array $professionalIds): Procedure
    {
        $procedure = Procedure::create($data);
        $procedure->professionals()->sync($professionalIds);
        $procedure->equipment()->sync($equipmentIds);

        return $procedure->fresh(self::RELATIONS);
    }

    public function update(Procedure $procedure, array $data, array $equipmentIds, array $professionalIds): Procedure
    {
        $procedure->update($data);
        $procedure->professionals()->sync($professionalIds);
        $procedure->equipment()->sync($equipmentIds);

        return $procedure->load(self::RELATIONS);
    }

    public function deactivate(Procedure $procedure): Procedure
    {
        $procedure->update(['is_active' => false]);

        return $procedure->load(self::RELATIONS);
    }

    public function activate(Procedure $procedure): Procedure
    {
        $procedure->update(['is_active' => true]);

        return $procedure->load(self::RELATIONS);
    }

    public function delete(Procedure $procedure): void
    {
        $procedure->delete();
    }

    public function findActiveForClinic(string $clinicId, string $id): ?Procedure
    {
        return $this->findActiveForClinicIn(Procedure::class, $clinicId, $id);
    }

    public function bookableOnline(string $clinicId): Collection
    {
        return Procedure::query()
            ->where('clinic_id', $clinicId)
            ->where('is_active', true)
            ->where('available_online', true)
            ->whereHas('professionals', fn (Builder $query) => $this->activeInClinic($query, $clinicId))
            ->orderBy('name')
            ->get();
    }

    public function activeProfessionals(Procedure $procedure): Collection
    {
        return $this->activeInClinic($procedure->professionals(), $procedure->clinic_id)
            ->orderBy('name')
            ->orderBy('users.id')
            ->get();
    }

    public function equipmentIds(Procedure $procedure): array
    {
        return $procedure->equipment()
            ->where('equipment.clinic_id', $procedure->clinic_id)
            ->orderBy('equipment.id')
            ->pluck('equipment.id')
            ->all();
    }

    public function hasProfessional(Procedure $procedure, string $professionalId): bool
    {
        // O vínculo não basta: users não tem escopo de tenant, então a clínica
        // do procedimento é reafirmada aqui.
        return $procedure->professionals()
            ->where('users.clinic_id', $procedure->clinic_id)
            ->whereKey($professionalId)
            ->exists();
    }

    private function activeInClinic(Builder|BelongsToMany $query, string $clinicId): Builder|BelongsToMany
    {
        return $this->whereProfessionalInClinic($query, $clinicId)
            ->where('users.is_active', true);
    }

    public function inactiveWithUpcomingAppointments(string $clinicId, CarbonInterface $moment): Collection
    {
        return $this->inactiveWithUpcomingAppointmentsIn(Procedure::class, 'procedure_id', $clinicId, $moment);
    }
}
