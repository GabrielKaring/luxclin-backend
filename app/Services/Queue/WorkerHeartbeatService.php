<?php

declare(strict_types=1);

namespace App\Services\Queue;

use App\DTOs\Queue\WorkerHeartbeatData;
use App\Enums\QueueWorkerState;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Log;
use Throwable;

class WorkerHeartbeatService
{
    private ?float $beatenAt = null;

    public function __construct(private readonly RedisFactory $redis) {}

    public function beat(): void
    {
        $now = microtime(true);

        if ($this->beatenAt !== null && ($now - $this->beatenAt) < $this->interval()) {
            return;
        }

        try {
            $this->write($now);
        } catch (Throwable) {

        } finally {
            $this->beatenAt = $now;
        }
    }

    public function snapshot(): WorkerHeartbeatData
    {
        return $this->read(fn (Connection $redis, float $oldest): array => $redis->zrangebyscore(
            $this->key(), (string) $oldest, '+inf', ['withscores' => true]
        ));
    }

    public function localSnapshot(): WorkerHeartbeatData
    {
        return $this->read(function (Connection $redis, float $oldest): array {
            $score = $redis->zscore($this->key(), $this->workerId());

            return $score !== false && $score !== null && (float) $score >= $oldest
                ? [$this->workerId() => $score]
                : [];
        });
    }

    private function write(float $now): void
    {
        /** @param \Redis $pipe o pipeline entrega o cliente cru, não o wrapper do Laravel */
        $this->connection()->pipeline(function ($pipe) use ($now): void {
            $pipe->zremrangebyscore($this->key(), '-inf', '('.($now - $this->ttl()));
            $pipe->zadd($this->key(), $now, $this->workerId());
            $pipe->expire($this->key(), $this->ttl() * 2);
        });
    }

    /**
     * @param  callable(Connection, float): array<string, mixed>  $query
     */
    private function read(callable $query): WorkerHeartbeatData
    {
        try {
            $beats = $query($this->connection(), microtime(true) - $this->ttl());
        } catch (Throwable $e) {
            Log::warning('Não foi possível ler o heartbeat do worker da fila.', [
                'exception' => $e->getMessage(),
            ]);

            return new WorkerHeartbeatData(QueueWorkerState::Unknown, null, 0);
        }

        if ($beats === []) {
            return new WorkerHeartbeatData(QueueWorkerState::Stale, null, 0);
        }

        return new WorkerHeartbeatData(
            QueueWorkerState::Ok,
            CarbonImmutable::createFromTimestamp(max(array_map('floatval', $beats)), config('app.timezone')),
            count($beats),
        );
    }

    private function connection(): Connection
    {
        return $this->redis->connection(config('queue.connections.redis.connection'));
    }

    private function workerId(): string
    {
        return gethostname() ?: 'desconhecido';
    }

    private function key(): string
    {
        return (string) config('queue.heartbeat.key');
    }

    private function ttl(): int
    {
        return (int) config('queue.heartbeat.ttl');
    }

    private function interval(): int
    {
        return (int) config('queue.heartbeat.interval');
    }
}
