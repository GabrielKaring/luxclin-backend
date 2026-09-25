<?php

declare(strict_types=1);

namespace App\DTOs\Client;

use App\Models\User;
use Carbon\CarbonInterface;

readonly class ClientListEntry
{
    public function __construct(
        public User $client,
        public int $completedSessions,
        public ?CarbonInterface $firstVisit,
        public ?CarbonInterface $lastVisit,
    ) {}
}
