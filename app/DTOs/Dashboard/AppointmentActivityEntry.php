<?php

declare(strict_types=1);

namespace App\DTOs\Dashboard;

use App\Enums\ActivityActorKind;
use App\Enums\AppointmentActivity;
use Carbon\CarbonInterface;

readonly class AppointmentActivityEntry
{
    public function __construct(
        public int $id,
        public CarbonInterface $occurredAt,
        public ActivityActorKind $actorKind,
        public ?string $actorName,
        public AppointmentActivity $action,
        public string $appointmentId,
        public CarbonInterface $appointmentStartsAt,
        public ?string $clientName,
        public ?string $procedureName,
    ) {}
}
