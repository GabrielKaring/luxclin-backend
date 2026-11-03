<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Client\ClientImportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class AnalyzeClientImportChunk implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $clinicId,
        public readonly string $clientImportId,
        public readonly int $generation,
        public readonly int $fromLine,
    ) {}

    public function handle(ClientImportService $imports): void
    {
        $imports->analyze($this->clinicId, $this->clientImportId, $this->generation, $this->fromLine);
    }

    public function failed(Throwable $e): void
    {
        app(ClientImportService::class)->failAnalysis($this->clinicId, $this->clientImportId, $this->generation, $e);
    }
}
