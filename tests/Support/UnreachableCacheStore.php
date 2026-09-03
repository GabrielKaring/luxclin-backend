<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

final class UnreachableCacheStore
{
    public readonly RuntimeException $failure;

    public function __construct()
    {
        $this->failure = new RuntimeException('store de cache inatingível');
    }

    public function get(string $key, mixed $default = null): mixed
    {
        throw $this->failure;
    }

    /**
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        throw $this->failure;
    }
}
