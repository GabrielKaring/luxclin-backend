<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Client\ClientImportRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ImportClientsChunk implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $clinicId,
        public readonly string $clientImportId,
        public readonly int $generation,
    ) {}

    public function handle(ClientImportRunner $runner): void
    {
        $runner->run($this->clinicId, $this->clientImportId, $this->generation);
    }

    public function failed(Throwable $e): void
    {
        app(ClientImportRunner::class)->fail($this->clinicId, $this->clientImportId, $this->generation, $e);
    }
}
