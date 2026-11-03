<?php

declare(strict_types=1);

namespace App\Enums;

enum ActivityLogName: string
{
    case Auth = 'auth';

    case MedicalRecords = 'medical-records';

    case Privacy = 'privacy';

    case Permissions = 'permissions';

    case Trial = 'trial';

    case Billing = 'billing';

    case ClientExports = 'client-exports';

    case ClientImports = 'client-imports';
}
