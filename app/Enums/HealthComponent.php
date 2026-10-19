<?php

declare(strict_types=1);

namespace App\Enums;

enum HealthComponent: string
{
    case Database = 'database';

    case Redis = 'redis';

    case Storage = 'storage';

    public function takesApiDown(): bool
    {
        return match ($this) {
            self::Database, self::Redis => true,
            self::Storage => false,
        };
    }
}
