<?php

declare(strict_types=1);

namespace App\Services\Health;

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Throwable;

class RedisProbe
{
    public function __construct(private readonly RedisFactory $redis) {}

    public function isReachable(): bool
    {
        try {
            $this->redis->connection(config('queue.connections.redis.connection'))->ping();

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
