<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Appointment;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class AppointmentRepository implements AppointmentRepositoryInterface
{
    /**
     * Status que não ocupam recurso (não geram conflito de agenda).
     *
     * @var list<string>
     */
    private const INACTIVE_STATUSES = [
        Appointment::STATUS_CANCELLED,
        Appointment::STATUS_NO_SHOW,
    ];

    public function hasOverlap(
        string $clinicId,
        string $column,
        string $resourceId,
        Carbon $startsAt,
        Carbon $endsAt,
        bool $lock = false,
        ?string $ignoreId = null,
    ): bool {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->where($column, $resourceId)
            ->whereNotIn('status', self::INACTIVE_STATUSES)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            // Sobreposição de intervalos semiabertos: [starts_at, ends_at)
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->exists();
    }

    public function create(array $data): Appointment
    {
        return Appointment::create($data)->fresh();
    }

    public function listForRange(string $clinicId, Carbon $from, Carbon $to, ?string $professionalId = null): Collection
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->where('starts_at', '<', $to)
            ->where('ends_at', '>', $from)
            ->when($professionalId, fn ($q) => $q->where('professional_id', $professionalId))
            ->with(['client', 'professional', 'procedure', 'room'])
            ->orderBy('starts_at')
            ->get();
    }

    public function findForClinic(string $clinicId, string $id): ?Appointment
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->find($id);
    }

    public function activeBetween(string $clinicId, Carbon $from, Carbon $to): Collection
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->whereNotIn('status', self::INACTIVE_STATUSES)
            ->where('starts_at', '<', $to)
            ->where('ends_at', '>', $from)
            ->get(['id', 'professional_id', 'room_id', 'equipment_id', 'starts_at', 'ends_at']);
    }
}
