<?php

declare(strict_types=1);

namespace App\Enums;

enum TrialActivity: string
{
    case Started = 'started';

    case Denied = 'denied';

    case Converted = 'converted';

    case Expired = 'expired';

    case DeletionWarned = 'deletion_warned';

    case Purged = 'purged';
}
