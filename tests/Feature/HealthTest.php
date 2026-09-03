<?php

declare(strict_types=1);

use App\DTOs\Queue\WorkerHeartbeatData;
use App\Enums\QueueWorkerState;
use App\Services\Auth\OAuthCleanupSignal;
use App\Services\Queue\WorkerHeartbeatService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\FakeWorkerHeartbeatService;
use Tests\Support\UnreachableCacheStore;

uses(RefreshDatabase::class);

function bindHealthHeartbeat(QueueWorkerState $state, int $workersAlive = 0, ?CarbonImmutable $lastBeatAt = null): void
{
    app()->instance(
        WorkerHeartbeatService::class,
        new FakeWorkerHeartbeatService(new WorkerHeartbeatData($state, $lastBeatAt, $workersAlive))
    );
}

it('GET /api/health retorna 200 com status ok', function (): void {
    bindHealthHeartbeat(QueueWorkerState::Ok, 1, CarbonImmutable::now());

    $this->getJson('/api/health')
        ->assertOk()
        ->assertJsonStructure(['status', 'timestamp', 'services' => ['database']])
        ->assertJson(['status' => 'ok', 'services' => ['database' => 'ok']]);
});

it('expõe o heartbeat do worker no campo queue sem afetar status nem services', function (QueueWorkerState $state, int $workersAlive, ?CarbonImmutable $lastBeatAt): void {
    bindHealthHeartbeat($state, $workersAlive, $lastBeatAt);

    $response = $this->getJson('/api/health')
        ->assertOk()
        ->assertJson(['status' => 'ok', 'services' => ['database' => 'ok']])
        ->assertJsonPath('queue.worker', $state->value)
        ->assertJsonPath('queue.workers_alive', $workersAlive);

    expect($response->json('services'))->not->toHaveKey('queue');

    if ($lastBeatAt === null) {
        $response->assertJsonPath('queue.last_heartbeat_at', null);
    } else {
        $response->assertJsonPath('queue.last_heartbeat_at', $lastBeatAt->toIso8601String());
    }
})->with([
    'worker vivo' => [QueueWorkerState::Ok, 2, CarbonImmutable::parse('2026-09-03T10:00:00-03:00')],
    'worker sem batida na janela' => [QueueWorkerState::Stale, 0, null],
]);

it('expõe o sinal de faxina do OAuth em oauth_cleanup sem afetar status nem services', function (): void {
    bindHealthHeartbeat(QueueWorkerState::Ok);
    $this->freezeTime();

    app(OAuthCleanupSignal::class)->recordFailure();

    $response = $this->getJson('/api/health')
        ->assertOk()
        ->assertJson(['status' => 'ok', 'services' => ['database' => 'ok']])
        ->assertJsonPath('oauth_cleanup.consecutive_failures', 1)
        ->assertJsonPath('oauth_cleanup.failing_since', now()->toIso8601String());

    expect($response->json('services'))->not->toHaveKey('oauth_cleanup');
});

it('mantém o /api/health em 200 com contagem desconhecida quando o store de cache está fora do ar', function (): void {
    bindHealthHeartbeat(QueueWorkerState::Ok);

    Cache::swap(new UnreachableCacheStore);

    $this->getJson('/api/health')
        ->assertOk()
        ->assertJson(['status' => 'ok'])
        ->assertJsonPath('oauth_cleanup.consecutive_failures', null);
});
