<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Room;
use Illuminate\Pagination\LengthAwarePaginator;

interface RoomRepositoryInterface
{
    public function list(string $clinicId, ?string $search = null): LengthAwarePaginator;

    /**
     * IDs das salas ativas da clínica (usado no cálculo de disponibilidade).
     *
     * @return list<string>
     */
    public function activeIds(string $clinicId): array;

    /**
     * Busca uma sala ativa da clínica, ou null se inexistente/inativa.
     */
    public function findActiveForClinic(string $clinicId, string $id): ?Room;

    public function create(array $data): Room;

    public function update(Room $room, array $data): Room;

    public function deactivate(Room $room): Room;
}
