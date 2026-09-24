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
        public float $totalInvestment,
    ) {}
}
