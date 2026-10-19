<?php

declare(strict_types=1);

namespace App\Enums;

enum ActivityActorKind: string
{
    case System = 'system';

    case Client = 'client';

    case Staff = 'staff';
}
