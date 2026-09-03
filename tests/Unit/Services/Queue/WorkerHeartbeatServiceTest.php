<?php

declare(strict_types=1);

use App\Enums\QueueWorkerState;
use App\Services\Queue\WorkerHeartbeatService;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection;
use Tests\Support\FakeRedisQueueConnection;

function heartbeatServiceOver(Connection $connection): WorkerHeartbeatService
{
    $factory = Mockery::mock(RedisFactory::class);
    $factory->shouldReceive('connection')->andReturn($connection);

    return new WorkerHeartbeatService($factory);
}

beforeEach(function (): void {
    $this->key = config('queue.heartbeat.key');
    $this->connection = new FakeRedisQueueConnection;
    $this->service = heartbeatServiceOver($this->connection);
});

describe('beat', function (): void {
    it('grava a própria batida no conjunto ordenado com TTL de duas vezes o TTL do heartbeat', function (): void {
        $before = microtime(true);
        $this->service->beat();
        $after = microtime(true);

        $score = $this->connection->zscore($this->key, gethostname());

        expect($score)->toBeGreaterThanOrEqual($before)->toBeLessThanOrEqual($after)
            ->and($this->connection->ttlFor($this->key))->toBe(config('queue.heartbeat.ttl') * 2);
    });

    it('remove do conjunto só quem venceu o TTL, preservando um worker vivo e um na borda da janela', function (): void {
        $this->connection->seedMember($this->key, 'worker-morto', microtime(true) - config('queue.heartbeat.ttl') - 10);
        $this->connection->seedMember($this->key, 'worker-vivo', microtime(true) - 1);
        $this->connection->seedMember($this->key, 'worker-na-borda', microtime(true) - config('queue.heartbeat.ttl') + 1);

        $this->service->beat();

        expect($this->connection->zscore($this->key, 'worker-morto'))->toBeFalse()
            ->and($this->connection->zscore($this->key, 'worker-vivo'))->not->toBeFalse()
            ->and($this->connection->zscore($this->key, 'worker-na-borda'))->not->toBeFalse();
    });

    it('não grava de novo quando beat() é chamado outra vez antes do intervalo configurado passar', function (): void {
        $this->service->beat();
        $firstScore = $this->connection->zscore($this->key, gethostname());

        $this->service->beat();
        $secondScore = $this->connection->zscore($this->key, gethostname());

        expect($secondScore)->toEqual($firstScore);
    });

    it('grava de novo quando chamado outra vez depois do intervalo configurado ter passado', function (): void {
        config(['queue.heartbeat.interval' => 0]);

        $this->service->beat();
        $firstScore = $this->connection->zscore($this->key, gethostname());

        usleep(1_000);
        $this->service->beat();
        $secondScore = $this->connection->zscore($this->key, gethostname());

        expect($secondScore)->toBeGreaterThan($firstScore);
    });

    it('não propaga exceção e marca o intervalo mesmo quando a escrita no Redis falha', function (): void {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('pipeline')->once()->andThrow(new RuntimeException('conexão recusada'));

        $service = heartbeatServiceOver($connection);

        $service->beat();
        $service->beat();
    });
});

describe('snapshot', function (): void {
    it('classifica como stale quando nenhuma batida está dentro da janela', function (callable $seed): void {
        $seed($this->connection, $this->key);

        $snapshot = $this->service->snapshot();

        expect($snapshot->state)->toBe(QueueWorkerState::Stale)
            ->and($snapshot->workersAlive)->toBe(0)
            ->and($snapshot->lastBeatAt)->toBeNull();
    })->with([
        'nenhuma batida registrada' => [fn (FakeRedisQueueConnection $c, string $key): mixed => null],
        'única batida fora da janela' => [
            fn (FakeRedisQueueConnection $c, string $key): mixed => $c->seedMember($key, 'worker-antigo', microtime(true) - config('queue.heartbeat.ttl') - 5),
        ],
    ]);

    it('classifica como ok e agrega workers_alive e lastBeatAt quando há batidas de hosts diferentes dentro da janela', function (): void {
        $older = microtime(true) - 5;
        $newer = microtime(true) - 1;

        $this->connection->seedMember($this->key, 'worker-a', $older);
        $this->connection->seedMember($this->key, 'worker-b', $newer);

        $snapshot = $this->service->snapshot();

        expect($snapshot->state)->toBe(QueueWorkerState::Ok)
            ->and($snapshot->workersAlive)->toBe(2)
            ->and($snapshot->lastBeatAt->getTimestamp())->toBe((int) $newer);
    });

    it('classifica como unknown quando a leitura do Redis falha', function (): void {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('zrangebyscore')->andThrow(new RuntimeException('conexão recusada'));

        $snapshot = heartbeatServiceOver($connection)->snapshot();

        expect($snapshot->state)->toBe(QueueWorkerState::Unknown)
            ->and($snapshot->workersAlive)->toBe(0)
            ->and($snapshot->lastBeatAt)->toBeNull();
    });
});

describe('localSnapshot', function (): void {
    it('classifica como ok quando a batida do próprio host está dentro da janela', function (): void {
        $this->connection->seedMember($this->key, gethostname(), microtime(true));

        $snapshot = $this->service->localSnapshot();

        expect($snapshot->state)->toBe(QueueWorkerState::Ok)
            ->and($snapshot->workersAlive)->toBe(1);
    });

    it('classifica como stale quando um worker irmão está vivo mas o próprio host não bateu', function (): void {
        $this->connection->seedMember($this->key, 'worker-irmao', microtime(true));

        $snapshot = $this->service->localSnapshot();

        expect($snapshot->state)->toBe(QueueWorkerState::Stale)
            ->and($snapshot->workersAlive)->toBe(0);
    });
});
