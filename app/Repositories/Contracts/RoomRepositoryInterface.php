<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Room;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

interface RoomRepositoryInterface extends HasUniqueNamePerClinic, ScopedByClinic
{
    public function list(string $clinicId, ?string $search = null): LengthAwarePaginator;

    /**
     * IDs das salas ativas da clínica (usado no cálculo de disponibilidade).
     *
     * @return list<string>
     */
    public function activeIds(string $clinicId): array;

    /**
     * Salas ativas da clínica, ordenadas por nome.
     *
     * @return Collection<int, Room>
     */
    public function activeForClinic(string $clinicId): Collection;

    /**
     * Busca uma sala ativa da clínica, ou null se inexistente/inativa.
     */
    public function findActiveForClinic(string $clinicId, string $id): ?Room;

    /**
     * @param  list<string>  $ids
     */
    public function lockForUpdate(array $ids): void;

    public function create(array $data): Room;

    public function update(Room $room, array $data): Room;

    public function deactivate(Room $room): Room;

    public function activate(Room $room): Room;

    public function delete(Room $room): void;

    /**
     * Desativados que ainda têm agendamento a partir do instante informado.
     *
     * @return Collection<int, Room>
     */
    public function inactiveWithUpcomingAppointments(string $clinicId, CarbonInterface $moment): Collection;
}
