<?php

declare(strict_types=1);

namespace App\Enums;

enum DataSubjectRequestStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
}
