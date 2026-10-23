<?php

declare(strict_types=1);

namespace App\Enums;

enum DataSubjectRequestOrigin: string
{
    case Subject = 'subject';
    case Clinic = 'clinic';
}
