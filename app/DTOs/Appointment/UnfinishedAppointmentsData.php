<?php

declare(strict_types=1);

namespace App\DTOs\Appointment;

use App\Models\Appointment;
use Illuminate\Support\Collection;

readonly class UnfinishedAppointmentsData
{
    /**
     * @param  Collection<int, Appointment>  $appointments
     */
    public function __construct(
        public Collection $appointments,
        public int $total,
    ) {}
}
