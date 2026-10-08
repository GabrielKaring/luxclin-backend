<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Enums\SetupGuideStep;
use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\SetupGuideRepositoryInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class ClinicSetupGuideService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly SetupGuideRepositoryInterface $setupGuide,
    ) {}

    /**
     * @throws ModelNotFoundException
     */
    public function forActor(User $actor): ClinicSetupGuide
    {
        $clinic = $this->clinics->find($actor->clinic_id) ?? throw new ModelNotFoundException;

        $steps = array_map(
            fn (SetupGuideStep $step): array => ['step' => $step, 'completed' => $this->isCompleted($step, $clinic)],
            SetupGuideStep::cases(),
        );

        $completedAt = $clinic->setup_guide_completed_at;

        if ($completedAt === null && ! in_array(false, array_column($steps, 'completed'), true)) {
            $completedAt = $this->clinics->markSetupGuideCompleted($clinic->id, now());
        }

        return new ClinicSetupGuide($completedAt, $steps);
    }

    private function isCompleted(SetupGuideStep $step, Clinic $clinic): bool
    {
        return match ($step) {
            SetupGuideStep::Clinic => $clinic->clinic_settings_confirmed_at !== null
                || $clinic->onboarding_completed_at !== null,
            SetupGuideStep::Team => $this->setupGuide->hasActiveProfessional($clinic->id),
            SetupGuideStep::Rooms => $this->setupGuide->hasActiveRoomAndEquipment($clinic->id),
            SetupGuideStep::Procedures => $this->setupGuide->hasProcedure($clinic->id),
            SetupGuideStep::Patients => $this->setupGuide->hasPatient($clinic->id),
            SetupGuideStep::Appointments => $this->setupGuide->hasAppointment($clinic->id),
        };
    }
}
