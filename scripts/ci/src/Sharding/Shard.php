<?php

declare(strict_types=1);

namespace Ci\Sharding;

final readonly class Shard
{
    /**
     * @param  list<string>  $files
     */
    public function __construct(
        public int $number,
        public float $weight,
        public array $files,
    ) {}
}
