<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\DTOs\Portal\ClientAppointmentFilters;
use App\Enums\ActivityLogEvent;
use App\Enums\AppointmentStatus;
use App\Enums\ClientAppointmentScope;
use App\Models\Appointment;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AppointmentRepository implements AppointmentRepositoryInterface
{
    public function firstOverlap(
        string $clinicId,
        string $column,
        string $resourceId,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        bool $lock = false,
        ?string $ignoreId = null,
    ): ?Appointment {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->where($column, $resourceId)
            ->whereNotIn('status', AppointmentStatus::valuesFreeingAgenda())
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->overlapping($startsAt, $endsAt)
            ->orderBy('starts_at')
            ->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->with(['professional', 'room'])
            ->first();
    }

    public function firstEquipmentOverlap(
        string $clinicId,
        array $equipmentIds,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        bool $lock = false,
        ?string $ignoreId = null,
    ): ?Appointment {
        if ($equipmentIds === []) {
            return null;
        }

        $firstReservedName = DB::table('appointment_equipment')
            ->join('equipment', 'equipment.id', '=', 'appointment_equipment.equipment_id')
            ->whereColumn('appointment_equipment.appointment_id', 'appointments.id')
            ->whereIn('equipment.id', $equipmentIds)
            ->selectRaw('min(equipment.name)');

        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->whereHas('equipment', fn ($q) => $q->whereIn('equipment.id', $equipmentIds))
            ->whereNotIn('status', AppointmentStatus::valuesFreeingAgenda())
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->overlapping($startsAt, $endsAt)
            ->orderBy('starts_at')
            ->orderBy($firstReservedName)
            ->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->with(['equipment' => fn (BelongsToMany $q) => $q->whereIn('equipment.id', $equipmentIds)->reorder('equipment.name')])
            ->first();
    }

    public function create(array $data, array $equipmentIds = []): Appointment
    {
        $appointment = Appointment::create($data);

        $appointment->equipment()->attach(array_fill_keys($equipmentIds, $this->equipmentReservation($appointment)));
        $this->logReservedEquipmentChange($appointment, [], $equipmentIds);

        return $appointment->fresh();
    }

    public function listForRange(string $clinicId, CarbonInterface $from, CarbonInterface $to, ?string $professionalId = null): Collection
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->overlapping($from, $to)
            ->when($professionalId, fn ($q) => $q->where('professional_id', $professionalId))
            ->with(['client', 'professional', 'procedure', 'room', 'equipment', 'reminder'])
            ->orderBy('starts_at')
            ->get();
    }

    public function findForClinic(string $clinicId, string $id, bool $lock = false): ?Appointment
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->find($id);
    }

    public function findForClinicIgnoringViewer(string $clinicId, string $id, bool $lock = false): ?Appointment
    {
        return Appointment::query()
            ->withoutGlobalScope('tenant')
            ->where('clinic_id', $clinicId)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->find($id);
    }

    public function findForClientForUpdate(string $clientId, string $id): ?Appointment
    {
        return Appointment::query()
            ->where('client_id', $clientId)
            ->lockForUpdate()
            ->find($id);
    }

    public function listForClient(string $clientId, ClientAppointmentFilters $filters): LengthAwarePaginator
    {
        return Appointment::query()
            ->where('client_id', $clientId)
            ->with(['procedure:id,name,duration_minutes', 'professional:id,name'])
            ->when($filters->procedureId, fn ($q, string $id) => $q->where('procedure_id', $id))
            ->when($filters->status, fn ($q, AppointmentStatus $status) => $q->where('status', $status))
            ->tap(match ($filters->scope) {
                ClientAppointmentScope::Upcoming => fn ($q) => $q->where('starts_at', '>=', now())->orderBy('starts_at'),
                ClientAppointmentScope::Past => fn ($q) => $q->where('starts_at', '<', now())->orderByDesc('starts_at'),
                null => fn ($q) => $q->orderByDesc('starts_at'),
            })
            ->orderBy('id')
            ->paginate($filters->perPage);
    }

    public function update(Appointment $appointment, array $data, ?array $equipmentIds = null): Appointment
    {
        $appointment->update($data);

        if ($equipmentIds !== null) {
            $reserved = $appointment->equipment()->pluck('equipment.id')->all();
            $appointment->equipment()->sync(array_fill_keys($equipmentIds, $this->equipmentReservation($appointment)));
            $this->logReservedEquipmentChange($appointment, $reserved, $equipmentIds);
        } elseif ($appointment->wasChanged(['starts_at', 'ends_at', 'status'])) {
            $this->refreshEquipmentReservation($appointment);
        }

        return $appointment->fresh();
    }

    public function refreshEquipmentReservation(Appointment $appointment): void
    {
        $appointment->equipment()->newPivotQuery()->update($this->equipmentReservation($appointment));
    }

    /**
     * O conjunto reservado é uma foto dos equipamentos do procedimento no
     * momento da escrita e não se deduz do histórico do procedimento. Vai numa
     * entrada própria porque a do agendamento nasce no evento do model, antes
     * de a reserva ser gravada, e nem existe quando só o conjunto muda.
     *
     * @param  list<string>  $old
     * @param  list<string>  $new
     */
    private function logReservedEquipmentChange(Appointment $appointment, array $old, array $new): void
    {
        sort($old);
        sort($new);

        if ($old === $new) {
            return;
        }

        activity($appointment->getActivitylogOptions()->logName)
            ->performedOn($appointment)
            ->event(ActivityLogEvent::Updated->value)
            ->withProperties([
                'attributes' => ['equipment_ids' => $new],
                'old' => ['equipment_ids' => $old],
            ])
            ->log(ActivityLogEvent::Updated->value);
    }

    /**
     * Período e ocupação que a reserva de equipamento replica do agendamento,
     * para a constraint do banco enxergar o mesmo que a agenda.
     *
     * @return array{starts_at: CarbonInterface, ends_at: CarbonInterface, occupies_agenda: bool}
     */
    private function equipmentReservation(Appointment $appointment): array
    {
        return [
            'starts_at' => $appointment->starts_at,
            'ends_at' => $appointment->ends_at,
            'occupies_agenda' => $appointment->status->occupiesAgenda() && ! $appointment->trashed(),
        ];
    }

    public function activeBetween(string $clinicId, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->whereNotIn('status', AppointmentStatus::valuesFreeingAgenda())
            ->overlapping($from, $to)
            ->with('equipment:id')
            ->get(['id', 'professional_id', 'room_id', 'starts_at', 'ends_at']);
    }

    public function sumCompletedPriceBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, ?string $professionalId = null): float
    {
        return (float) Appointment::query()
            ->where('clinic_id', $clinicId)
            ->where('status', AppointmentStatus::Completed)
            ->where('starts_at', '>=', $from)
            ->where('starts_at', '<', $until)
            ->when($professionalId, fn (Builder $q) => $q->where('professional_id', $professionalId))
            ->sum('price');
    }

    public function completedBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, ?string $professionalId = null): Collection
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->where('status', AppointmentStatus::Completed)
            ->where('starts_at', '>=', $from)
            ->where('starts_at', '<', $until)
            ->when($professionalId, fn (Builder $q) => $q->where('professional_id', $professionalId))
            ->with(['professional:id,name,deleted_at', 'procedure:id,name,deleted_at'])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get(['id', 'clinic_id', 'professional_id', 'procedure_id', 'starts_at', 'price']);
    }

    public function countByStatusBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, ?string $professionalId = null): array
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->where('starts_at', '>=', $from)
            ->where('starts_at', '<', $until)
            ->when($professionalId, fn (Builder $q) => $q->where('professional_id', $professionalId))
            ->toBase()
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total): int => (int) $total)
            ->all();
    }

    public function countAndSumPriceWithStatusBetween(string $clinicId, AppointmentStatus $status, CarbonInterface $from, CarbonInterface $until): array
    {
        $row = Appointment::query()
            ->where('clinic_id', $clinicId)
            ->where('status', $status)
            ->where('starts_at', '>=', $from)
            ->where('starts_at', '<', $until)
            ->toBase()
            ->selectRaw('COUNT(*) AS total, COALESCE(SUM(price), 0) AS amount')
            ->first();

        return [
            'count' => (int) $row->total,
            'amount' => round((float) $row->amount, 2),
        ];
    }

    public function sumCompletedPriceByDayBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, string $timezone, ?string $professionalId = null): array
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->where('status', AppointmentStatus::Completed)
            ->where('starts_at', '>=', $from)
            ->where('starts_at', '<', $until)
            ->when($professionalId, fn (Builder $q) => $q->where('professional_id', $professionalId))
            ->toBase()
            ->selectRaw("DATE(starts_at AT TIME ZONE 'UTC' AT TIME ZONE ?) AS day, SUM(price) AS revenue", [$timezone])
            ->groupBy('day')
            ->orderBy('day')
            ->pluck('revenue', 'day')
            ->map(fn ($revenue): float => round((float) $revenue, 2))
            ->all();
    }

    public function sumCompletedPriceByProcedureBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, ?string $professionalId = null): array
    {
        return Appointment::query()
            ->where('appointments.clinic_id', $clinicId)
            ->where('appointments.status', AppointmentStatus::Completed)
            ->where('appointments.starts_at', '>=', $from)
            ->where('appointments.starts_at', '<', $until)
            ->when($professionalId, fn (Builder $q) => $q->where('appointments.professional_id', $professionalId))
            ->join('procedures', 'procedures.id', '=', 'appointments.procedure_id')
            ->toBase()
            ->selectRaw(
                'procedures.id AS procedure_id,'
                .' procedures.name AS name,'
                .' procedures.category AS category,'
                .' procedures.deleted_at IS NOT NULL AS is_deleted,'
                .' SUM(appointments.price) AS revenue,'
                .' COUNT(*) AS appointments_count',
            )
            ->groupBy('procedures.id', 'procedures.name', 'procedures.category')
            ->orderByDesc('revenue')
            ->orderBy('procedures.name')
            ->orderBy('procedures.id')
            ->get()
            ->map(fn ($row): array => [
                'procedure_id' => $row->procedure_id,
                'name' => $row->name,
                'category' => $row->category,
                'is_deleted' => (bool) $row->is_deleted,
                'revenue' => round((float) $row->revenue, 2),
                'appointments_count' => (int) $row->appointments_count,
            ])
            ->all();
    }

    public function sumCompletedPriceByProfessionalBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until): array
    {
        return Appointment::query()
            ->where('appointments.clinic_id', $clinicId)
            ->where('appointments.status', AppointmentStatus::Completed)
            ->where('appointments.starts_at', '>=', $from)
            ->where('appointments.starts_at', '<', $until)
            ->join('users', 'users.id', '=', 'appointments.professional_id')
            ->toBase()
            ->selectRaw(
                'users.id AS professional_id,'
                .' users.name AS name,'
                .' users.deleted_at IS NOT NULL AS is_deleted,'
                .' COUNT(*) AS sessions,'
                .' SUM(appointments.price) AS gross_revenue',
            )
            ->groupBy('users.id', 'users.name')
            ->orderByDesc('gross_revenue')
            ->orderBy('users.name')
            ->orderBy('users.id')
            ->get()
            ->map(fn ($row): array => [
                'professional_id' => $row->professional_id,
                'name' => $row->name,
                'is_deleted' => (bool) $row->is_deleted,
                'sessions' => (int) $row->sessions,
                'gross_revenue' => round((float) $row->gross_revenue, 2),
            ])
            ->all();
    }

    public function openStartingAfter(string $clinicId, CarbonInterface $moment): Collection
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->whereIn('status', AppointmentStatus::valuesStillOpen())
            ->where('starts_at', '>', $moment)
            ->orderBy('starts_at')
            ->get();
    }

    public function pendingStartingBetween(string $clinicId, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->where('status', AppointmentStatus::Pending)
            ->whereNull('review_reason')
            ->where('starts_at', '>=', $from)
            ->where('starts_at', '<', $to)
            ->with('client')
            ->orderBy('starts_at')
            ->get();
    }

    public function lockStillOpen(string $clinicId, array $ids): Collection
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->whereKey($ids)
            ->whereIn('status', AppointmentStatus::valuesStillOpen())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    public function openInRoomOverlapping(string $clinicId, string $roomId, CarbonInterface $from, CarbonInterface $to, CarbonInterface $moment): Collection
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->where('room_id', $roomId)
            ->whereIn('status', AppointmentStatus::valuesStillOpen())
            ->where('starts_at', '>', $moment)
            ->overlapping($from, $to)
            ->with('room')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    public function upcomingOpenForProfessional(string $clinicId, string $professionalId, CarbonInterface $moment, int $limit): Collection
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->where('professional_id', $professionalId)
            ->whereIn('status', AppointmentStatus::valuesStillOpen())
            ->where('starts_at', '>=', $moment)
            ->with(['client:id,name,deleted_at', 'procedure:id,name,deleted_at'])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    public function inProgressEndedBefore(string $clinicId, CarbonInterface $endedBefore, ?string $professionalId, int $limit): Collection
    {
        return $this->inProgressEndedBeforeQuery($clinicId, $endedBefore, $professionalId)
            ->with(['client', 'professional', 'procedure', 'room', 'equipment', 'reminder'])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    public function countInProgressEndedBefore(string $clinicId, CarbonInterface $endedBefore, ?string $professionalId): int
    {
        return $this->inProgressEndedBeforeQuery($clinicId, $endedBefore, $professionalId)->count();
    }

    /**
     * @return Builder<Appointment>
     */
    private function inProgressEndedBeforeQuery(string $clinicId, CarbonInterface $endedBefore, ?string $professionalId): Builder
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->where('status', AppointmentStatus::InProgress)
            ->where('ends_at', '<', $endedBefore)
            ->when($professionalId, fn (Builder $q) => $q->where('professional_id', $professionalId));
    }

    public function openForProfessionalStartingAfter(string $clinicId, string $professionalId, CarbonInterface $moment): Collection
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->where('professional_id', $professionalId)
            ->whereIn('status', AppointmentStatus::valuesStillOpen())
            ->where('starts_at', '>', $moment)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    public function hasOpenForClientStartingAfter(string $clinicId, string $clientId, CarbonInterface $moment): bool
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->where('client_id', $clientId)
            ->whereIn('status', AppointmentStatus::valuesStillOpen())
            ->where('starts_at', '>', $moment)
            ->exists();
    }

    public function countOpenForProfessionalOverlapping(string $clinicId, string $professionalId, CarbonInterface $from, CarbonInterface $to): int
    {
        return Appointment::query()
            ->where('clinic_id', $clinicId)
            ->where('professional_id', $professionalId)
            ->whereIn('status', AppointmentStatus::valuesStillOpen())
            ->overlapping($from, $to)
            ->count();
    }
}
