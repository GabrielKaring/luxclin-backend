<?php

declare(strict_types=1);

use App\DTOs\Queue\WorkerHeartbeatData;
use App\Enums\QueueWorkerState;
use App\Services\Queue\WorkerHeartbeatService;
use Illuminate\Queue\Events\Looping;
use Tests\Support\FakeWorkerHeartbeatService;

it('bate o heartbeat quando o worker inicia uma iteração do laço', function (): void {
    $fake = new FakeWorkerHeartbeatService(new WorkerHeartbeatData(QueueWorkerState::Ok, null, 0));
    app()->instance(WorkerHeartbeatService::class, $fake);

    event(new Looping('redis', 'default'));

    expect($fake->wasBeaten())->toBeTrue();
});
