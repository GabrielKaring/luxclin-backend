<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Room;
use App\Repositories\Contracts\RoomRepositoryInterface;
use Illuminate\Pagination\LengthAwarePaginator;

class RoomRepository implements RoomRepositoryInterface
{
    public function list(string $clinicId, ?string $search = null): LengthAwarePaginator
    {
        return Room::query()
            ->where('clinic_id', $clinicId)
            ->when($search, fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', ['%' . mb_strtolower($search) . '%']))
            ->orderBy('name')
            ->paginate(15);
    }

    public function create(array $data): Room
    {
        return Room::create($data)->fresh();
    }

    public function update(Room $room, array $data): Room
    {
        $room->update($data);

        return $room->fresh();
    }

    public function deactivate(Room $room): Room
    {
        $room->update(['is_active' => false]);

        return $room->fresh();
    }
}
