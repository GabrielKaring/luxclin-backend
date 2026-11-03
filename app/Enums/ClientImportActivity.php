<?php

declare(strict_types=1);

namespace App\Enums;

enum ClientImportActivity: string
{
    case Requested = 'client_import.requested';
    case Completed = 'client_import.completed';
    case Expired = 'client_import.expired';
}
