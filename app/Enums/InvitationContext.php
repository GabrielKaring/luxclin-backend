<?php

declare(strict_types=1);

namespace App\Enums;

enum InvitationContext: string
{
    case CLINIC_ONBOARDING = 'clinic_onboarding';
    case PASSWORD_RESET = 'password_reset';
    case LOGIN_LOCK = 'login_lock';

    public function expiresInMinutes(): int
    {
        return match ($this) {
            self::CLINIC_ONBOARDING => (int) config('auth.onboarding_invite_expire_hours') * 60,
            self::PASSWORD_RESET => (int) config('auth.password_reset_expire_minutes'),
            self::LOGIN_LOCK => (int) config('auth.login_lock_link_expire_minutes'),
        };
    }
}
