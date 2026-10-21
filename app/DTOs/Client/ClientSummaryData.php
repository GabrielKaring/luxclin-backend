<?php

declare(strict_types=1);

namespace App\DTOs\Client;

use Carbon\CarbonInterface;

readonly class ClientSummaryData
{
    public function __construct(
        public int $completedSessions,
        public ?CarbonInterface $firstVisit,
        public ?CarbonInterface $lastVisit,
        public ?CarbonInterface $nextAppointment,
        public ?float $totalInvestment,
    ) {}

    public function withoutTotalInvestment(): self
    {
        return new self(
            completedSessions: $this->completedSessions,
            firstVisit: $this->firstVisit,
            lastVisit: $this->lastVisit,
            nextAppointment: $this->nextAppointment,
            totalInvestment: null,
        );
    }
}
