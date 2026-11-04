<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\Repositories\Contracts\ProfessionalAbsenceRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

class ProfessionalAssignmentRules
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly ProfessionalAbsenceRepositoryInterface $absences,
    ) {}

    public function isActive(string $clinicId, string $professionalId): bool
    {
        return $this->users->findForClinic($clinicId, $professionalId)?->is_active === true;
    }

    public function isActiveProfessionalInClinic(string $clinicId, string $professionalId): bool
    {
        return $this->isActive($clinicId, $professionalId) && $this->users->isProfessionalInClinic($professionalId, $clinicId);
    }

    /**
     * @throws ValidationException
     */
    public function assertActive(string $clinicId, string $professionalId): void
    {
        if (! $this->isActive($clinicId, $professionalId)) {
            throw ValidationException::withMessages([
                'professional_id' => ['O profissional está inativo.'],
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    public function assertNotAbsent(string $clinicId, string $professionalId, CarbonInterface $startsAt, CarbonInterface $endsAt): void
    {
        if ($this->absences->overlapsForProfessional($clinicId, $professionalId, $startsAt, $endsAt)) {
            throw ValidationException::withMessages([
                'professional_id' => ['O profissional estará ausente no período escolhido.'],
            ]);
        }
    }
}
