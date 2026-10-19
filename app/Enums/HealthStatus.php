<?php

declare(strict_types=1);

namespace App\Enums;

use Symfony\Component\HttpFoundation\Response;

enum HealthStatus: string
{
    case Ok = 'ok';

    case Degraded = 'degraded';

    case Unavailable = 'unavailable';

    public function httpStatus(): int
    {
        return match ($this) {
            self::Ok, self::Degraded => Response::HTTP_OK,
            self::Unavailable => Response::HTTP_SERVICE_UNAVAILABLE,
        };
    }
}
