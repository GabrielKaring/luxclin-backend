<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Redis\Connections\Connection;

class FakeRedisQueueConnection extends Connection
{
    /** @var array<string, array<string, float>> */
    private array $sets = [];

    /** @var array<string, int> */
    private array $ttls = [];

    public function createSubscription($channels, Closure $callback, $method = 'subscribe'): void
    {
        // Não usado pelo WorkerHeartbeatService.
    }

    public function pipeline(Closure $callback): void
    {
        $callback($this);
    }

    public function zremrangebyscore(string $key, string $min, string $max): void
    {
        [$floor, $floorExclusive] = $this->parseBound($min);
        [$ceiling, $ceilingExclusive] = $this->parseBound($max);

        foreach ($this->sets[$key] ?? [] as $member => $score) {
            $aboveFloor = $floorExclusive ? $score > $floor : $score >= $floor;
            $belowCeiling = $ceilingExclusive ? $score < $ceiling : $score <= $ceiling;

            if ($aboveFloor && $belowCeiling) {
                unset($this->sets[$key][$member]);
            }
        }
    }

    public function zadd(string $key, float $score, string $member): void
    {
        $this->sets[$key][$member] = $score;
    }

    public function expire(string $key, int $seconds): void
    {
        $this->ttls[$key] = $seconds;
    }

    public function zrangebyscore(string $key, string $min, string $max, array $options = []): array
    {
        [$floor, $floorExclusive] = $this->parseBound($min);
        [$ceiling, $ceilingExclusive] = $this->parseBound($max);

        $result = [];

        foreach ($this->sets[$key] ?? [] as $member => $score) {
            $aboveFloor = $floorExclusive ? $score > $floor : $score >= $floor;
            $belowCeiling = $ceilingExclusive ? $score < $ceiling : $score <= $ceiling;

            if ($aboveFloor && $belowCeiling) {
                $result[$member] = $score;
            }
        }

        return ($options['withscores'] ?? false) ? $result : array_keys($result);
    }

    public function zscore(string $key, string $member): float|false
    {
        return $this->sets[$key][$member] ?? false;
    }

    public function ttlFor(string $key): ?int
    {
        return $this->ttls[$key] ?? null;
    }

    public function seedMember(string $key, string $member, float $score): void
    {
        $this->sets[$key][$member] = $score;
    }

    /**
     * @return array{0: float, 1: bool}
     */
    private function parseBound(string $bound): array
    {
        if ($bound === '-inf') {
            return [-INF, false];
        }

        if ($bound === '+inf') {
            return [INF, false];
        }

        if (str_starts_with($bound, '(')) {
            return [(float) substr($bound, 1), true];
        }

        return [(float) $bound, false];
    }
}
