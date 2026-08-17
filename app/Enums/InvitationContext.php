<?php

declare(strict_types=1);

namespace App\Enums;

enum InvitationContext: string
{
    case CLINIC_ONBOARDING = 'clinic_onboarding';

    public function expiresInHours(): int
    {
        return match ($this) {
            self::CLINIC_ONBOARDING => (int) config('auth.onboarding_invite_expire_hours'),
        };
    }
}
