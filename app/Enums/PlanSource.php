<?php

declare(strict_types=1);

namespace App\Enums;

enum PlanSource: string
{
    case Trial = 'trial';

    case Gateway = 'gateway';

    case Manual = 'manual';

    case Legacy = 'legacy';
}
