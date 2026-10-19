<?php

declare(strict_types=1);

namespace App\Services\Resource;

use App\Models\Room;
use App\Models\User;
use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Services\Clinic\ClinicProfile;
use App\Support\DayPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;

class RoomService
{
    public function __construct(
        private readonly RoomRepositoryInterface $rooms,
        private readonly OccupancyService $occupancy,
        private readonly MaintenanceService $maintenance,
        private readonly ClinicProfile $clinic,
    ) {}

    public function list(User $admin, int $perPage, ?string $search = null, ?bool $active = null): LengthAwarePaginator
    {
        return $this->rooms->list($admin->clinic_id, $perPage, $search, $active);
    }

    /**
     * @return array{
     *     date: string,
     *     rate: int|null,
     *     busy_minutes: int,
     *     available_minutes: int,
     *     maintenance_upcoming: int,
     *     rooms: list<array{id: string, name: string, rate: int|null, busy_minutes: int, in_use: array{appointment_id: string, client_name: string, professional_name: string, ends_at: string}|null, maintenance: array{window_id: string, ends_at: string, notes: string|null}|null}>
     * }
     */
    public function occupancyToday(User $admin): array
    {
        $timezone = $this->clinic->timezoneOf($admin->clinic_id);
        $day = DayPeriod::today($timezone);

        $now = CarbonImmutable::now();

        $occupancy = $this->occupancy->forDay($admin->clinic, $day);
        $running = $this->occupancy->inUseAt($admin->clinic, $now);
        $parked = $this->maintenance->activeByResourceAt($admin, $now);

        return [
            'date' => $day->value,
            'rate' => $occupancy['rate'],
            'busy_minutes' => $occupancy['busy_minutes'],
            'available_minutes' => $occupancy['available_minutes'],
            'maintenance_upcoming' => $this->maintenance->upcomingCount($admin),
            'rooms' => array_map(
                fn (array $room): array => [
                    ...$room,
                    'in_use' => $running[$room['id']] ?? null,
                    'maintenance' => $parked[$room['id']] ?? null,
                ],
                $occupancy['rooms'],
            ),
        ];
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

    public function deactivate(Room $room): Room
    {
        return $this->rooms->deactivate($room);
    }

    public function activate(Room $room): Room
    {
        return $this->rooms->activate($room);
    }

    public function delete(Room $room): void
    {
        $this->rooms->delete($room);
    }
}
