<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ClinicRole;
use App\Models\Appointment;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;
use App\Repositories\Concerns\QueriesProfessionalsInClinic;
use App\Repositories\Concerns\QueriesUsersByRoleInClinic;
use App\Repositories\Contracts\SetupGuideRepositoryInterface;

class SetupGuideRepository implements SetupGuideRepositoryInterface
{
    use QueriesProfessionalsInClinic, QueriesUsersByRoleInClinic;

    private const PATIENT_ROLE = 'client';

    public function hasActiveProfessional(string $clinicId): bool
    {
        return $this->withProfessionalProfileInClinic($clinicId)
            ->whereNotExists($this->roleInClinic($clinicId, [ClinicRole::Owner->value]))
            ->where('users.is_active', true)
            ->exists();
    }

    public function hasActiveRoomAndEquipment(string $clinicId): bool
    {
        return Room::query()->where('clinic_id', $clinicId)->where('is_active', true)->exists()
            && Equipment::query()->where('clinic_id', $clinicId)->where('is_active', true)->exists();
    }

    public function hasProcedure(string $clinicId): bool
    {
        return Procedure::query()->where('clinic_id', $clinicId)->exists();
    }

    public function hasPatient(string $clinicId): bool
    {
        return $this->withRoleInClinic($clinicId, [self::PATIENT_ROLE])->exists();
    }

    public function hasAppointment(string $clinicId): bool
    {
        return Appointment::query()->where('clinic_id', $clinicId)->exists();
    }
}
