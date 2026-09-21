<?php

declare(strict_types=1);

namespace App\Services\Resource;

use App\Models\Room;
use App\Models\User;
use App\Repositories\Contracts\RoomRepositoryInterface;
use Illuminate\Pagination\LengthAwarePaginator;

class RoomService
{
    public function __construct(
        private readonly RoomRepositoryInterface $rooms,
    ) {}

    public function list(User $admin, ?string $search = null): LengthAwarePaginator
    {
        return $this->rooms->list($admin->clinic_id, $search);
    }

    public function create(User $admin, string $name, int $capacity): Room
    {
        return $this->rooms->create([
            'clinic_id' => $admin->clinic_id,
            'name' => $name,
            'capacity' => $capacity,
        ]);
    }

    public function update(User $admin, Room $room, string $name, int $capacity): Room
    {
        return $this->rooms->update($room, compact('name', 'capacity'));
    }

    public function deactivate(User $admin, Room $room): Room
    {
        return $this->rooms->deactivate($room);
    }

    public function activate(User $admin, Room $room): Room
    {
        return $this->rooms->activate($room);
    }

    public function delete(User $admin, Room $room): void
    {
        $this->rooms->delete($room);
    }
}
