<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Redis\Factory;
use RuntimeException;

final class SingleConnectionRedisFactory implements Factory
{
    public function __construct(private readonly string $reachableConnection) {}

    public function connection($name = null): object
    {
        if ($name !== $this->reachableConnection) {
            throw new RuntimeException("Conexão Redis [{$name}] inalcançável.");
        }

        return new class
        {
            public function ping(): bool
            {
                return true;
            }
        };
    }
}
