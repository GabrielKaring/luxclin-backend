<?php

declare(strict_types=1);

namespace App\Services\Resource;

use App\Enums\AppointmentStatus;
use App\Exceptions\ClinicScheduleException;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\Room;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Services\Appointment\AppointmentTimeRules;
use App\Support\DayPeriod;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

class OccupancyService
{
    public function __construct(
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly RoomRepositoryInterface $rooms,
        private readonly EquipmentRepositoryInterface $equipment,
        private readonly AppointmentTimeRules $timeRules,
    ) {}

    public function forDay(Clinic $clinic, DayPeriod $day): array
    {
        $window = $this->businessWindow($clinic, $day);
        $minutesPerRoom = $this->windowMinutes($window);

        $rooms = $this->rooms->activeForClinic($clinic->id);

        $perRoom = $this->minutesByResource(
            $this->appointments->activeBetween($clinic->id, $day->start, $day->end()),
            $window,
            fn (Appointment $appointment): array => $appointment->room_id === null ? [] : [$appointment->room_id],
        );

        $busy = array_sum($perRoom);
        $available = $minutesPerRoom * $rooms->count();

        return [
            'rate' => $this->rate($busy, $available),
            'busy_minutes' => $busy,
            'available_minutes' => $available,
            'rooms' => $rooms
                ->map(fn (Room $room): array => [
                    'id' => $room->id,
                    'name' => $room->name,
                    'rate' => $this->rate($perRoom[$room->id] ?? 0, $minutesPerRoom),
                    'busy_minutes' => $perRoom[$room->id] ?? 0,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * O aparelho inativo é listado, mas fica fora do denominador e não soma minuto ocupado.
     */
    public function equipmentForDay(Clinic $clinic, DayPeriod $day): array
    {
        $window = $this->businessWindow($clinic, $day);
        $minutesPerItem = $this->windowMinutes($window);

        $equipment = $this->equipment->listWithRoom($clinic->id);

        $perItem = $this->minutesByResource(
            $this->appointments->activeBetween($clinic->id, $day->start, $day->end()),
            $window,
            fn (Appointment $appointment): array => $appointment->equipment->modelKeys(),
        );

        $items = $equipment
            ->map(fn (Equipment $item): array => [
                'id' => $item->id,
                'name' => $item->name,
                'room' => $item->room === null ? null : ['id' => $item->room->id, 'name' => $item->room->name],
                'is_active' => $item->is_active,
                'rate' => $item->is_active ? $this->rate($perItem[$item->id] ?? 0, $minutesPerItem) : null,
                'busy_minutes' => $item->is_active ? ($perItem[$item->id] ?? 0) : 0,
            ])
            ->values()
            ->all();

        $busy = array_sum(array_column($items, 'busy_minutes'));
        $available = $minutesPerItem * $equipment->where('is_active', true)->count();

        return [
            'rate' => $this->rate($busy, $available),
            'busy_minutes' => $busy,
            'available_minutes' => $available,
            'equipment' => $items,
        ];
    }

    public function inUseAt(Clinic $clinic, CarbonImmutable $moment): array
    {
        return $this->runningAt($clinic, $moment)
            ->filter(fn (Appointment $appointment): bool => $appointment->room_id !== null)
            ->keyBy('room_id')
            ->map(fn (Appointment $appointment): array => $this->inUse($appointment))
            ->all();
    }

    public function equipmentInUseAt(Clinic $clinic, CarbonImmutable $moment): array
    {
        $inUse = [];

        foreach ($this->runningAt($clinic, $moment) as $appointment) {
            foreach ($appointment->equipment as $item) {
                $inUse[$item->id] = $this->inUse($appointment);
            }
        }

        return $inUse;
    }

    /**
     * @return array{0: Carbon, 1: Carbon}|null
     */
    private function businessWindow(Clinic $clinic, DayPeriod $day): ?array
    {
        try {
            return $this->timeRules->businessWindowFor($clinic, Carbon::parse($day->value, $clinic->timezone));
        } catch (ClinicScheduleException) {
            return null;
        }
    }

    private function windowMinutes(?array $window): int
    {
        return $window === null ? 0 : (int) $window[0]->diffInMinutes($window[1]);
    }

    /**
     * @param  Closure(Appointment): list<string>  $heldBy
     * @return array<string, int>
     */
    private function minutesByResource(Collection $booked, ?array $window, Closure $heldBy): array
    {
        if ($window === null) {
            return [];
        }

        $minutes = [];

        foreach ($booked as $appointment) {
            $start = $appointment->starts_at->max($window[0]);
            $end = $appointment->ends_at->min($window[1]);

            if ($end->lte($start)) {
                continue;
            }

            $span = (int) $start->diffInMinutes($end);

            foreach ($heldBy($appointment) as $resourceId) {
                $minutes[$resourceId] = ($minutes[$resourceId] ?? 0) + $span;
            }
        }

        return $minutes;
    }

    /**
     * @return Collection<int, Appointment>
     */
    private function runningAt(Clinic $clinic, CarbonImmutable $moment): Collection
    {
        return $this->appointments
            ->listForRange($clinic->id, $moment, $moment->addMinute())
            ->filter(fn (Appointment $appointment): bool => $this->occupies($appointment));
    }

    /**
     * @return array{appointment_id: string, client_name: string, professional_name: string, ends_at: string}
     */
    private function inUse(Appointment $appointment): array
    {
        return [
            'appointment_id' => $appointment->id,
            'client_name' => (string) $appointment->client?->name,
            'professional_name' => (string) $appointment->professional?->name,
            'ends_at' => $appointment->ends_at->toIso8601String(),
        ];
    }

    private function occupies(Appointment $appointment): bool
    {
        return ! in_array($appointment->status->value, AppointmentStatus::valuesFreeingAgenda(), true);
    }

    private function rate(int $busy, int $available): ?int
    {
        return $available === 0 ? null : (int) round(($busy / $available) * 100);
    }
}
