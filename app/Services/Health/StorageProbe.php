<?php

declare(strict_types=1);

namespace App\Services\Health;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemManager;
use Throwable;

class StorageProbe
{
    private const SENTINEL_KEY = 'health/sentinel';

    private const TIMEOUT_SECONDS = 1.5;

    public function __construct(private readonly FilesystemManager $filesystems) {}

    public function isReachable(): bool
    {
        try {
            $this->disk()->exists(self::SENTINEL_KEY);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function disk(): Filesystem
    {
        return $this->filesystems->build([
            ...config('filesystems.disks.'.config('clinical.disk', 'clinical')),
            'http' => ['connect_timeout' => self::TIMEOUT_SECONDS, 'timeout' => self::TIMEOUT_SECONDS],
            'retries' => 0,
            'credentials' => false,
        ]);
    }
}
