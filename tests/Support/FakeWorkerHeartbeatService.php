<?php

declare(strict_types=1);

namespace Tests\Support;

use App\DTOs\Queue\WorkerHeartbeatData;
use App\Services\Queue\WorkerHeartbeatService;

class FakeWorkerHeartbeatService extends WorkerHeartbeatService
{
    private bool $beaten = false;

    public function __construct(
        private readonly WorkerHeartbeatData $snapshot,
        private readonly ?WorkerHeartbeatData $localSnapshot = null,
    ) {}

    public function beat(): void
    {
        $this->beaten = true;
    }

    public function wasBeaten(): bool
    {
        return $this->beaten;
    }

    public function snapshot(): WorkerHeartbeatData
    {
        return $this->snapshot;
    }

    public function localSnapshot(): WorkerHeartbeatData
    {
        return $this->localSnapshot ?? $this->snapshot;
    }
}
