<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Equipment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

interface EquipmentRepositoryInterface extends HasUniqueNamePerClinic, ScopedByClinic
{
    public function list(string $clinicId, ?string $search = null): LengthAwarePaginator;

    /**
     * Equipamentos ativos da clínica, ordenados por nome, para alimentar
     * seletores. Sem paginação, ao contrário do `list`.
     *
     * @return Collection<int, Equipment>
     */
    public function lookup(string $clinicId): Collection;

    /**
     * Equipamentos não excluídos da clínica, ativos e inativos, com a sala, ordenados por nome.
     *
     * @return Collection<int, Equipment>
     */
    public function listWithRoom(string $clinicId): Collection;

    public function findForClinic(string $clinicId, string $id): ?Equipment;

    /**
     * Equipamentos da clínica entre os ids informados, em ordem de nome.
     *
     * @param  list<string>  $ids
     * @return Collection<int, Equipment>
     */
    public function findManyForClinic(string $clinicId, array $ids): Collection;

    /**
     * Trava as linhas (FOR UPDATE), em ordem de id.
     *
     * @param  list<string>  $ids
     */
    public function lockForUpdate(array $ids): void;

    public function create(array $data): Equipment;

    public function update(Equipment $equipment, array $data): Equipment;

    public function deactivate(Equipment $equipment): Equipment;

    public function activate(Equipment $equipment): Equipment;

    public function delete(Equipment $equipment): void;

    /**
     * Desativados que ainda têm agendamento a partir do instante informado.
     *
     * @return Collection<int, Equipment>
     */
    public function inactiveWithUpcomingAppointments(string $clinicId, CarbonInterface $moment): Collection;
}
