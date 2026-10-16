<?php

declare(strict_types=1);

namespace App\Enums;

enum TrialFingerprintKind: string
{
    case Email = 'email';

    case Document = 'document';
}
