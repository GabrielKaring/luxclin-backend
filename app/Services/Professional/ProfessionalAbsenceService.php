<?php

declare(strict_types=1);

namespace App\Services\Professional;

use App\Enums\ResourceConflictKind;
use App\Exceptions\ResourceConflictException;
use App\Models\ProfessionalAbsence;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\ProfessionalAbsenceRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Clinic\ClinicProfile;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProfessionalAbsenceService
{
    public function __construct(
        private readonly ProfessionalAbsenceRepositoryInterface $absences,
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly ClinicProfile $clinic,
        private readonly UserRepositoryInterface $users,
    ) {}

    /**
     * @return Collection<int, ProfessionalAbsence>
     */
    public function list(User $professional): Collection
    {
        return $this->absences->notEndedForProfessional($professional->clinic_id, $professional->id, Carbon::now());
    }

    /**
     * @throws ValidationException
     * @throws ResourceConflictException
     */
    public function schedule(User $professional, array $data): ProfessionalAbsence
    {
        return DB::transaction(function () use ($professional, $data): ProfessionalAbsence {
            $this->users->lockForUpdate($professional->id);

            [$startsAt, $endsAt] = $this->availablePeriod($professional, $data, null);

            return $this->absences->create([
                'clinic_id' => $professional->clinic_id,
                'user_id' => $professional->id,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'reason' => $data['reason'] ?? null,
            ]);
        });
    }

    /**
     * @throws ModelNotFoundException
     * @throws ValidationException
     * @throws ResourceConflictException
     */
    public function reschedule(User $professional, string $id, array $data): ProfessionalAbsence
    {
        $absence = $this->find($professional, $id);

        return DB::transaction(function () use ($professional, $absence, $data): ProfessionalAbsence {
            $this->users->lockForUpdate($professional->id);

            [$startsAt, $endsAt] = $this->availablePeriod($professional, $data, $absence->id);

            return $this->absences->update($absence, [
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'reason' => $data['reason'] ?? null,
            ]);
        });
    }

    /**
     * @throws ModelNotFoundException
     */
    public function cancel(User $professional, string $id): void
    {
        $this->absences->delete($this->find($professional, $id));
    }

    private function find(User $professional, string $id): ProfessionalAbsence
    {
        return $this->absences->findForProfessional($professional->clinic_id, $professional->id, $id)
            ?? throw new ModelNotFoundException;
    }

    /**
     * O período vem no fuso da clínica e é gravado em UTC.
     *
     * @return array{0: Carbon, 1: Carbon}
     *
     * @throws ValidationException
     * @throws ResourceConflictException
     */
    private function availablePeriod(User $professional, array $data, ?string $ignoreId): array
    {
        $timezone = $this->clinic->timezoneOf($professional->clinic_id);

        $start = Carbon::parse($data['starts_at'], $timezone)->utc();
        $end = Carbon::parse($data['ends_at'], $timezone)->utc();

        if ($end->lte($start)) {
            throw ValidationException::withMessages([
                'ends_at' => ['O fim da ausência precisa ser depois do início.'],
            ]);
        }

        if ($end->lte(Carbon::now())) {
            throw ValidationException::withMessages([
                'ends_at' => ['O fim da ausência precisa ser depois de agora.'],
            ]);
        }

        if ($this->absences->overlapsForProfessional($professional->clinic_id, $professional->id, $start, $end, $ignoreId)) {
            throw ValidationException::withMessages([
                'starts_at' => ['O profissional já tem uma ausência nesse período.'],
            ]);
        }

        $openAppointments = $this->appointments->countOpenForProfessionalOverlapping($professional->clinic_id, $professional->id, $start, $end);

        if ($openAppointments > 0) {
            throw new ResourceConflictException(
                'O profissional tem agendamentos pendentes ou confirmados no período da ausência.',
                ResourceConflictKind::Appointments,
                appointmentsCount: $openAppointments,
            );
        }

        return [$start, $end];
    }
}
