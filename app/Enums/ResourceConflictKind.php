<?php

declare(strict_types=1);

namespace App\Enums;

enum ResourceConflictKind: string
{
    case Professional = 'professional';

    case Room = 'room';

    case Equipment = 'equipment';

    case Appointments = 'appointments';

    case OnboardingStep = 'onboarding_step';
}
