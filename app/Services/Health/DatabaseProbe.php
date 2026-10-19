<?php

declare(strict_types=1);

namespace App\Services\Health;

use Illuminate\Database\DatabaseManager;
use Throwable;

class DatabaseProbe
{
    private const CONNECTION_NAME = 'health_probe';

    public function __construct(private readonly DatabaseManager $database) {}

    public function isReachable(): bool
    {
        try {
            $this->database->build($this->probeConfig())->getPdo();

            return true;
        } catch (Throwable) {
            return false;
        } finally {
            $this->database->purge(self::CONNECTION_NAME);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function probeConfig(): array
    {
        return [
            ...config('database.connections.'.config('database.default')),
            'name' => self::CONNECTION_NAME,
        ];
    }
}
