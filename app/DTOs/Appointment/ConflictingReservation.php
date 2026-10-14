<?php

declare(strict_types=1);

namespace App\DTOs\Appointment;

use Carbon\CarbonInterface;

/**
 * O recurso ocupado e o intervalo do agendamento que o ocupa.
 */
readonly class ConflictingReservation
{
    public function __construct(
        public string $id,
        public string $name,
        public CarbonInterface $startsAt,
        public CarbonInterface $endsAt,
    ) {}

    /**
     * @return array{id: string, name: string, starts_at: string, ends_at: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'starts_at' => $this->startsAt->toISOString(),
            'ends_at' => $this->endsAt->toISOString(),
        ];
    }
}
