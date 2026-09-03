<?php

declare(strict_types=1);

namespace App\Enums;

enum QueueWorkerState: string
{
    case Ok = 'ok';

    case Stale = 'stale';

    case Unknown = 'unknown';
}
