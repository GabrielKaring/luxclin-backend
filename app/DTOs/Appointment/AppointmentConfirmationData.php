<?php

declare(strict_types=1);

namespace App\DTOs\Appointment;

use App\Enums\AppointmentStatus;
use Carbon\CarbonImmutable;

readonly class AppointmentConfirmationData
{
    /**
     * @param  bool|null  $alreadyConfirmed  null na consulta; na confirmação, se o atendimento já estava confirmado
     */
    public function __construct(
        public AppointmentStatus $status,
        public CarbonImmutable $startsAt,
        public string $timezone,
        public string $clinicName,
        public ?bool $alreadyConfirmed = null,
    ) {}
}
