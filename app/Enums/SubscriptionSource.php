<?php

declare(strict_types=1);

namespace App\Enums;

enum SubscriptionSource: string
{
    case Gateway = 'gateway';

    case Manual = 'manual';

    case Legacy = 'legacy';

    public function planSource(): PlanSource
    {
        return match ($this) {
            self::Gateway => PlanSource::Gateway,
            self::Manual => PlanSource::Manual,
            self::Legacy => PlanSource::Legacy,
        };
    }
}
