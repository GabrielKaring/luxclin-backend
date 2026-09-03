<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Cache\CacheManager;

final class OverlappingCleanupFailureCache
{
    private bool $triggered = false;

    public function __construct(
        private readonly CacheManager $inner,
        private readonly string $watchedKey,
        private readonly Closure $onOverlap,
    ) {}

    public function increment(string $key, mixed $value = 1): int|bool
    {
        if ($key === $this->watchedKey && ! $this->triggered) {
            $this->triggered = true;
            ($this->onOverlap)();
        }

        return $this->inner->increment($key, $value);
    }

    /**
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->inner->{$method}(...$arguments);
    }
}
