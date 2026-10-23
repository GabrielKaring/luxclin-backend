<?php

declare(strict_types=1);

namespace App\Events;

use App\Enums\ClientExportStatus;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class ClientExportFinished implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(
        public readonly string $exportId,
        public readonly string $requestedBy,
        public readonly ClientExportStatus $status,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("users.{$this->requestedBy}");
    }

    public function broadcastAs(): string
    {
        return 'clients.export.finished';
    }

    /**
     * @return array{id: string, status: string}
     */
    public function broadcastWith(): array
    {
        return ['id' => $this->exportId, 'status' => $this->status->value];
    }
}
