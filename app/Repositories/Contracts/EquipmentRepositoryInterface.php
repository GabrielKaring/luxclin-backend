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

    public function findForClinic(string $clinicId, string $id): ?Equipment;

    public function create(array $data): Equipment;

    public function update(Equipment $equipment, array $data): Equipment;

    public function deactivate(Equipment $equipment): Equipment;

    /**
     * Desativados que ainda têm agendamento a partir do instante informado.
     *
     * @return Collection<int, Equipment>
     */
    public function inactiveWithUpcomingAppointments(string $clinicId, CarbonInterface $moment): Collection;
}
