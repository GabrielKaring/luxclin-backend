<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Cache\CacheManager;
use RuntimeException;

final class FailingSecondLockCache
{
    private int $calls = 0;

    public readonly RuntimeException $failure;

    public function __construct(
        private readonly CacheManager $inner,
        private readonly string $watchedKey,
    ) {
        $this->failure = new RuntimeException('trava indisponível');
    }

    public function lock(string $name, int $seconds = 0, ?string $owner = null): mixed
    {
        if ($name === $this->watchedKey) {
            $this->calls++;

            if ($this->calls === 2) {
                throw $this->failure;
            }
        }

        return $this->inner->lock($name, $seconds, $owner);
    }

    /**
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->inner->{$method}(...$arguments);
    }
}
