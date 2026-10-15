<?php

declare(strict_types=1);

namespace App\Enums;

enum ComponentHealth: string
{
    case Ok = 'ok';

    case Error = 'error';
}
