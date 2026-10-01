<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\Models\Appointment;
use App\Models\MaintenanceWindow;
use App\Models\ProfessionalAbsence;
use Illuminate\Support\Collection;

final readonly class DayOccupancy
{
    /**
     * @param  Collection<int, Appointment>  $appointments
     * @param  Collection<int, MaintenanceWindow>  $maintenance
     * @param  Collection<int, ProfessionalAbsence>  $absences
     */
    public function __construct(
        public Collection $appointments,
        public Collection $maintenance,
        public Collection $absences,
    ) {}
}
