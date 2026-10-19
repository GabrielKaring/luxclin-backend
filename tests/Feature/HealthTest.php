<?php

declare(strict_types=1);

use App\DTOs\Queue\WorkerHeartbeatData;
use App\Enums\QueueWorkerState;
use App\Services\Auth\OAuthCleanupSignal;
use App\Services\Health\DatabaseProbe;
use App\Services\Health\RedisProbe;
use App\Services\Health\StorageProbe;
use App\Services\Queue\WorkerHeartbeatService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Mockery\MockInterface;
use Tests\Support\FakeWorkerHeartbeatService;
use Tests\Support\SingleConnectionRedisFactory;
use Tests\Support\StubHealthProbes;
use Tests\Support\UnreachableCacheStore;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    StubHealthProbes::bind();
});

function bindHealthHeartbeat(QueueWorkerState $state, int $workersAlive = 0, ?CarbonImmutable $lastBeatAt = null): void
{
    app()->instance(
        WorkerHeartbeatService::class,
        new FakeWorkerHeartbeatService(new WorkerHeartbeatData($state, $lastBeatAt, $workersAlive))
    );
}

function useRealHealthProbes(): void
{
    foreach ([DatabaseProbe::class, RedisProbe::class, StorageProbe::class] as $probe) {
        app()->forgetInstance($probe);
    }
}

it('expõe o heartbeat do worker no campo queue sem afetar status nem services', function (QueueWorkerState $state, int $workersAlive, ?CarbonImmutable $lastBeatAt): void {
    bindHealthHeartbeat($state, $workersAlive, $lastBeatAt);

    $response = $this->getJson('/api/health')
        ->assertOk()
        ->assertJsonStructure(['status', 'timestamp', 'services' => ['database']])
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

it('deriva o código HTTP e o status do estado de cada serviço', function (bool $database, bool $redis, bool $storage, int $http, string $status): void {
    bindHealthHeartbeat(QueueWorkerState::Ok, 1);
    StubHealthProbes::bind($database, $redis, $storage);

    $response = $this->getJson('/api/health')->assertStatus($http);

    expect($response->json('status'))->toBe($status)
        ->and($response->json('services'))->toBe([
            'database' => $database ? 'ok' : 'error',
            'redis' => $redis ? 'ok' : 'error',
            'storage' => $storage ? 'ok' : 'error',
        ]);
})->with([
    'tudo respondendo' => [true, true, true, 200, 'ok'],
    'banco fora' => [false, true, true, 503, 'unavailable'],
    'redis fora' => [true, false, true, 503, 'unavailable'],
    'storage fora' => [true, true, false, 200, 'degraded'],
    'banco e redis fora' => [false, false, true, 503, 'unavailable'],
    'redis e storage fora' => [true, false, false, 503, 'unavailable'],
]);

it('responde ok pelas sondas reais quando banco, conexão Redis da fila e disco clínico respondem, sem gravar no disco', function (): void {
    bindHealthHeartbeat(QueueWorkerState::Ok, 1);
    useRealHealthProbes();

    $root = sys_get_temp_dir().'/health-probe-'.uniqid();
    File::ensureDirectoryExists($root);

    config([
        'queue.connections.redis.connection' => 'fila-do-worker',
        'clinical.disk' => 'disco-da-sonda',
        'filesystems.disks.disco-da-sonda' => ['driver' => 'local', 'root' => $root, 'throw' => true],
    ]);
    app()->instance('redis', new SingleConnectionRedisFactory('fila-do-worker'));

    $this->getJson('/api/health')
        ->assertOk()
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('services', ['database' => 'ok', 'redis' => 'ok', 'storage' => 'ok']);

    expect(File::allFiles($root, true))->toBe([])
        ->and(File::directories($root))->toBe([]);

    File::deleteDirectory($root);
});

it('responde 503 sem expor host, bucket, credencial nem mensagem de exceção quando as sondas reais falham', function (): void {
    bindHealthHeartbeat(QueueWorkerState::Ok, 1);
    useRealHealthProbes();

    $secrets = ['db-senha-secreta', 'redis-senha-secreta', 'bucket-secreto', 'r2-chave-secreta', 'r2-segredo-secreto', '127.0.0.1', 'SQLSTATE', 'refused'];

    config([
        'database.connections.pgsql.host' => '127.0.0.1',
        'database.connections.pgsql.port' => 1,
        'database.connections.pgsql.password' => 'db-senha-secreta',
        'database.redis.queue.host' => '127.0.0.1',
        'database.redis.queue.port' => 1,
        'database.redis.queue.password' => 'redis-senha-secreta',
        'clinical.disk' => 'clinical',
        'filesystems.disks.clinical.endpoint' => 'http://127.0.0.1:1',
        'filesystems.disks.clinical.bucket' => 'bucket-secreto',
        'filesystems.disks.clinical.key' => 'r2-chave-secreta',
        'filesystems.disks.clinical.secret' => 'r2-segredo-secreto',
    ]);
    app()->forgetInstance('redis');

    $response = $this->getJson('/api/health')
        ->assertStatus(503)
        ->assertJsonPath('status', 'unavailable')
        ->assertJsonPath('services', ['database' => 'error', 'redis' => 'error', 'storage' => 'error']);

    expect(array_keys($response->json()))->toBe(['status', 'timestamp', 'services', 'queue', 'oauth_cleanup']);

    foreach ($secrets as $secret) {
        expect($response->getContent())->not->toContain($secret);
    }
});

it('mede as sondas a cada requisição, sem reaproveitar o resultado anterior', function (): void {
    bindHealthHeartbeat(QueueWorkerState::Ok, 1);
    $this->mock(DatabaseProbe::class, function (MockInterface $mock): void {
        $mock->shouldReceive('isReachable')->andReturn(true, false);
    });

    $this->getJson('/api/health')->assertOk()->assertJsonPath('services.database', 'ok');

    $this->getJson('/api/health')->assertStatus(503)->assertJsonPath('services.database', 'error');
});
