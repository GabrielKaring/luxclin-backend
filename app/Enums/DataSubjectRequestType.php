<?php

declare(strict_types=1);

namespace App\Enums;

enum DataSubjectRequestType: string
{
    case Export = 'export';
    case Deletion = 'deletion';
}
