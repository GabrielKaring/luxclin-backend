<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\DTOs\Queue\WorkerHeartbeatData;
use App\Enums\QueueWorkerState;
use App\Services\Queue\WorkerHeartbeatService;
use Illuminate\Console\Command;

class QueueHeartbeatCheckCommand extends Command
{
    protected $signature = 'queue:heartbeat-check
        {--this-worker : Checa só o worker deste container, e não o deploy inteiro}';

    protected $description = 'Falha quando o worker da fila parou de bater o heartbeat';

    public function handle(WorkerHeartbeatService $heartbeat): int
    {
        $local = (bool) $this->option('this-worker');
        $snapshot = $local ? $heartbeat->localSnapshot() : $heartbeat->snapshot();

        return match ($snapshot->state) {
            QueueWorkerState::Ok => $this->alive($snapshot),
            QueueWorkerState::Stale => $this->dead($local
                ? 'O worker deste container não bateu o heartbeat dentro da janela.'
                : 'Nenhum worker bateu o heartbeat dentro da janela.'),
            QueueWorkerState::Unknown => $this->dead('Heartbeat ilegível: o Redis da fila não respondeu ou devolveu valor inválido.'),
        };
    }

    private function alive(WorkerHeartbeatData $snapshot): int
    {
        $this->components->info(
            "{$snapshot->workersAlive} worker(s) batendo, último em {$snapshot->lastBeatAt?->toIso8601String()}."
        );

        return self::SUCCESS;
    }

    private function dead(string $message): int
    {
        $this->components->error($message);

        return self::FAILURE;
    }
}
