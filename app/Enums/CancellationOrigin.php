<?php

declare(strict_types=1);

namespace App\Enums;

enum CancellationOrigin: string
{
    case Owner = 'owner';

    case Gateway = 'gateway';

    case Refund = 'refund';
}
