<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\Health\DatabaseProbe;
use App\Services\Health\RedisProbe;
use App\Services\Health\StorageProbe;
use Mockery;

final class StubHealthProbes
{
    public static function bind(bool $database = true, bool $redis = true, bool $storage = true): void
    {
        app()->instance(DatabaseProbe::class, self::answering(DatabaseProbe::class, $database));
        app()->instance(RedisProbe::class, self::answering(RedisProbe::class, $redis));
        app()->instance(StorageProbe::class, self::answering(StorageProbe::class, $storage));
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $probe
     * @return T
     */
    private static function answering(string $probe, bool $reachable): object
    {
        return Mockery::mock($probe)->shouldReceive('isReachable')->andReturn($reachable)->getMock();
    }
}
