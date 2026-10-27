<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Client\ClientExportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class GenerateClientExport implements ShouldQueue
{
    use Queueable;

    // Na falha, quem pediu tenta de novo pela tela; esperar o backoff do worker só atrasaria o aviso.
    public int $tries = 1;

    public function __construct(
        public readonly string $clinicId,
        public readonly string $clientExportId,
    ) {}

    public function handle(ClientExportService $exports): void
    {
        $exports->generate($this->clinicId, $this->clientExportId);
    }

    public function failed(Throwable $e): void
    {
        app(ClientExportService::class)->fail($this->clinicId, $this->clientExportId, $e);
    }
}
