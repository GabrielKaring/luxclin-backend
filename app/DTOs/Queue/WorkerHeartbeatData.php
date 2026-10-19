<?php

declare(strict_types=1);

namespace App\DTOs\Queue;

use App\Enums\QueueWorkerState;
use Carbon\CarbonImmutable;

readonly class WorkerHeartbeatData
{
    public function __construct(
        public QueueWorkerState $state,
        public ?CarbonImmutable $lastBeatAt,
        public int $workersAlive,
    ) {}
}
