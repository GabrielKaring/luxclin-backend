<?php

declare(strict_types=1);

namespace App\Services\Resource;

use App\Enums\AppointmentStatus;
use App\Exceptions\ClinicScheduleException;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Room;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Services\Appointment\AppointmentTimeRules;
use App\Support\DayPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

class OccupancyService
{
    public function __construct(
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly RoomRepositoryInterface $rooms,
        private readonly AppointmentTimeRules $timeRules,
    ) {}

    public function forDay(Clinic $clinic, DayPeriod $day): array
    {
        try {
            $window = $this->timeRules->businessWindowFor($clinic, Carbon::parse($day->value, $clinic->timezone));
        } catch (ClinicScheduleException) {
            $window = null;
        }
        $minutesPerRoom = $window === null ? 0 : (int) $window[0]->diffInMinutes($window[1]);

        $rooms = $this->rooms->activeForClinic($clinic->id);
        $booked = $this->appointments->activeBetween($clinic->id, $day->start, $day->end());

        $perRoom = $this->minutesByRoom($booked, $window);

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

    public function inUseAt(Clinic $clinic, CarbonImmutable $moment): array
    {
        $running = $this->appointments->listForRange($clinic->id, $moment, $moment->addMinute());

        return $running
            ->filter(fn (Appointment $appointment): bool => $appointment->room_id !== null && $this->occupies($appointment))
            ->keyBy('room_id')
            ->map(fn (Appointment $appointment): array => [
                'appointment_id' => $appointment->id,
                'client_name' => (string) $appointment->client?->name,
                'professional_name' => (string) $appointment->professional?->name,
                'ends_at' => $appointment->ends_at->toIso8601String(),
            ])
            ->all();
    }

    private function minutesByRoom(Collection $booked, ?array $window): array
    {
        if ($window === null) {
            return [];
        }

        $minutes = [];

        foreach ($booked as $appointment) {
            if ($appointment->room_id === null) {
                continue;
            }

            $start = $appointment->starts_at->max($window[0]);
            $end = $appointment->ends_at->min($window[1]);

            if ($end->lte($start)) {
                continue;
            }

            $minutes[$appointment->room_id] = ($minutes[$appointment->room_id] ?? 0) + (int) $start->diffInMinutes($end);
        }

        return $minutes;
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
