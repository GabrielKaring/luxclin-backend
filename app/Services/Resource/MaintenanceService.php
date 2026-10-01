<?php

declare(strict_types=1);

namespace App\Services\Resource;

use App\Models\Equipment;
use App\Models\MaintenanceWindow;
use App\Models\Room;
use App\Models\User;
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use App\Repositories\Contracts\MaintenanceWindowRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Services\Appointment\AppointmentReviewFlagging;
use App\Services\Clinic\ClinicProfile;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MaintenanceService
{
    private const UPCOMING_DAYS = 30;

    public function __construct(
        private readonly MaintenanceWindowRepositoryInterface $windows,
        private readonly RoomRepositoryInterface $rooms,
        private readonly EquipmentRepositoryInterface $equipment,
        private readonly ClinicProfile $clinic,
        private readonly AppointmentReviewFlagging $reviewFlagging,
    ) {}

    public function list(User $admin): LengthAwarePaginator
    {
        return $this->windows->list($admin->clinic_id);
    }

    public function schedule(User $admin, array $data): MaintenanceWindowSchedule
    {
        $type = $this->resolveType($data['maintainable_type']);

        $this->assertResourceExists($admin->clinic_id, $type, $data['maintainable_id']);

        [$startsAt, $endsAt] = $this->period($admin->clinic_id, $data['starts_at'], $data['ends_at']);

        return DB::transaction(function () use ($admin, $type, $data, $startsAt, $endsAt): MaintenanceWindowSchedule {
            $this->lockResource($type, $data['maintainable_id']);

            return $this->withFlaggedAppointments($this->windows->create([
                'clinic_id' => $admin->clinic_id,
                'maintainable_type' => $type,
                'maintainable_id' => $data['maintainable_id'],
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'notes' => $data['notes'] ?? null,
            ]));
        });
    }

    public function reschedule(User $admin, string $id, array $data): MaintenanceWindowSchedule
    {
        $window = $this->windows->findForClinic($admin->clinic_id, $id)
            ?? throw new ModelNotFoundException;

        [$startsAt, $endsAt] = $this->period($admin->clinic_id, $data['starts_at'], $data['ends_at']);

        return DB::transaction(function () use ($window, $data, $startsAt, $endsAt): MaintenanceWindowSchedule {
            $this->lockResource($window->maintainable_type, $window->maintainable_id);

            return $this->withFlaggedAppointments($this->windows->update($window, [
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'notes' => $data['notes'] ?? null,
            ]));
        });
    }

    /**
     * @throws ModelNotFoundException
     */
    public function cancel(User $admin, string $id): void
    {
        $window = $this->windows->findForClinic($admin->clinic_id, $id)
            ?? throw new ModelNotFoundException;

        $this->windows->delete($window);
    }

    public function upcomingCount(User $admin): int
    {
        $now = Carbon::now();

        return $this->windows
            ->startingBetween($admin->clinic_id, $now, $now->copy()->addDays(self::UPCOMING_DAYS))
            ->count();
    }

    public function activeByResourceAt(User $admin, CarbonInterface $moment): array
    {
        return $this->windows
            ->activeAt($admin->clinic_id, $moment)
            ->keyBy('maintainable_id')
            ->map(fn (MaintenanceWindow $window): array => [
                'window_id' => $window->id,
                'ends_at' => $window->ends_at->toISOString(),
                'notes' => $window->notes,
            ])
            ->all();
    }

    private function lockResource(string $type, string $id): void
    {
        if ($type === Room::class) {
            $this->rooms->lockForUpdate([$id]);

            return;
        }

        $this->equipment->lockForUpdate($id);
    }

    private function withFlaggedAppointments(MaintenanceWindow $window): MaintenanceWindowSchedule
    {
        $flagged = $window->maintainable_type === Room::class
            ? $this->reviewFlagging->flagUnderRoomMaintenance($window, $this->clinic->timezoneOf($window->clinic_id))
            : 0;

        return new MaintenanceWindowSchedule($window, $flagged);
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     *
     * @throws ValidationException
     */
    private function period(string $clinicId, string $startsAt, string $endsAt): array
    {
        $timezone = $this->clinic->timezoneOf($clinicId);

        $start = Carbon::parse($startsAt, $timezone)->utc();
        $end = Carbon::parse($endsAt, $timezone)->utc();

        if ($end->lte($start)) {
            throw ValidationException::withMessages([
                'ends_at' => ['O fim da manutenção precisa ser depois do início.'],
            ]);
        }

        return [$start, $end];
    }

    /**
     * @return class-string
     *
     * @throws ValidationException
     */
    private function resolveType(string $type): string
    {
        return match ($type) {
            'room' => Room::class,
            'equipment' => Equipment::class,
            default => throw ValidationException::withMessages([
                'maintainable_type' => ['Recurso inválido. Use room ou equipment.'],
            ]),
        };
    }

    /**
     * @param  class-string  $type
     *
     * @throws ValidationException
     */
    private function assertResourceExists(string $clinicId, string $type, string $id): void
    {
        $exists = $type === Room::class
            ? $this->rooms->existsInClinic($id, $clinicId)
            : $this->equipment->existsInClinic($id, $clinicId);

        if (! $exists) {
            throw ValidationException::withMessages([
                'maintainable_id' => ['Recurso não encontrado nesta clínica.'],
            ]);
        }
    }
}
