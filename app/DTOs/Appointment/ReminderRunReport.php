<?php

declare(strict_types=1);

namespace App\DTOs\Appointment;

readonly class ReminderRunReport
{
    public function __construct(
        public int $queued,
        public int $notSent,
        public int $failedAppointments,
        public int $failedClinics,
    ) {}

    public function failed(): bool
    {
        return $this->failedAppointments > 0 || $this->failedClinics > 0;
    }
}
