<?php

declare(strict_types=1);

namespace App\Enums;

enum ClientImportRowStatus: string
{
    case Valid = 'valid';
    case Duplicated = 'duplicated';
    case Rejected = 'rejected';
    case Imported = 'imported';
}
