<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Room;
use Illuminate\Pagination\LengthAwarePaginator;

interface RoomRepositoryInterface
{
    public function list(string $clinicId, ?string $search = null): LengthAwarePaginator;

    public function create(array $data): Room;

    public function update(Room $room, array $data): Room;

    public function deactivate(Room $room): Room;
}
