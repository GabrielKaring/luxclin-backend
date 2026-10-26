<?php

declare(strict_types=1);

namespace App\Enums;

enum ClientExportActivity: string
{
    case Requested = 'client_export.requested';
    case Completed = 'client_export.completed';
    case Failed = 'client_export.failed';
}
