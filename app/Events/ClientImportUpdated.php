<?php

declare(strict_types=1);

namespace App\Events;

use App\Enums\ClientImportStatus;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class ClientImportUpdated implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(
        public readonly string $importId,
        public readonly string $requestedBy,
        public readonly ClientImportStatus $status,
        public readonly int $processed,
        public readonly int $total,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("users.{$this->requestedBy}");
    }

    public function broadcastAs(): string
    {
        return 'clients.import.updated';
    }

    /**
     * @return array{id: string, status: string, processed: int, total: int}
     */
    public function broadcastWith(): array
    {
        return [
            'id' => $this->importId,
            'status' => $this->status->value,
            'processed' => $this->processed,
            'total' => $this->total,
        ];
    }
}
