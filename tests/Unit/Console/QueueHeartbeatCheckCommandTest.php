<?php

declare(strict_types=1);

use App\DTOs\Queue\WorkerHeartbeatData;
use App\Enums\QueueWorkerState;
use App\Services\Queue\WorkerHeartbeatService;
use Carbon\CarbonImmutable;
use Tests\Support\FakeWorkerHeartbeatService;

function heartbeatDataFor(QueueWorkerState $state): WorkerHeartbeatData
{
    return new WorkerHeartbeatData(
        $state,
        $state === QueueWorkerState::Ok ? CarbonImmutable::now() : null,
        $state === QueueWorkerState::Ok ? 2 : 0,
    );
}

it('reflete o snapshot certo no exit code e na mensagem, no modo certo', function (QueueWorkerState $state, bool $local, string $expectedMessage, int $expectedExit): void {
    $data = heartbeatDataFor($state);

    app()->instance(
        WorkerHeartbeatService::class,
        $local
            ? new FakeWorkerHeartbeatService(heartbeatDataFor(QueueWorkerState::Ok), $data)
            : new FakeWorkerHeartbeatService($data)
    );

    $this->artisan('queue:heartbeat-check', $local ? ['--this-worker' => true] : [])
        ->expectsOutputToContain($expectedMessage)
        ->assertExitCode($expectedExit);
})->with([
    'worker vivo, sem flag' => [QueueWorkerState::Ok, false, '2 worker(s) batendo', 0],
    'nenhum worker vivo, sem flag' => [QueueWorkerState::Stale, false, 'Nenhum worker bateu o heartbeat dentro da janela.', 1],
    'heartbeat ilegível, sem flag' => [QueueWorkerState::Unknown, false, 'Heartbeat ilegível: o Redis da fila não respondeu ou devolveu valor inválido.', 1],
    'este container sem bater, com --this-worker, mesmo com outros workers vivos' => [QueueWorkerState::Stale, true, 'O worker deste container não bateu o heartbeat dentro da janela.', 1],
]);
