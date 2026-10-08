<?php

declare(strict_types=1);

namespace App\Enums;

enum ClinicAccessStatus: string
{
    case Trial = 'trial';

    case TrialExpired = 'trial_expired';

    case Active = 'active';

    public function isConvertible(): bool
    {
        return match ($this) {
            self::Trial, self::TrialExpired => true,
            self::Active => false,
        };
    }

    public function allowsWrites(): bool
    {
        return match ($this) {
            self::Trial, self::Active => true,
            self::TrialExpired => false,
        };
    }
}
