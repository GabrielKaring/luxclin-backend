<?php

declare(strict_types=1);

namespace App\Enums;

enum SetupGuideStep: string
{
    case Clinic = 'clinic';

    case Team = 'team';

    case Rooms = 'rooms';

    case Procedures = 'procedures';

    case Patients = 'patients';

    case Appointments = 'appointments';
}
