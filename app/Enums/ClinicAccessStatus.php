<?php

declare(strict_types=1);

namespace App\Enums;

enum ClinicAccessStatus: string
{
    case Trial = 'trial';

    case TrialExpired = 'trial_expired';

    case Active = 'active';

    case PastDue = 'past_due';

    case Suspended = 'suspended';

    case Canceled = 'canceled';

    case Blocked = 'blocked';

    public function isConvertible(): bool
    {
        return match ($this) {
            self::Trial, self::TrialExpired => true,
            self::Active, self::PastDue, self::Suspended, self::Canceled, self::Blocked => false,
        };
    }

    public function followsSubscription(): bool
    {
        return match ($this) {
            self::Trial, self::TrialExpired => false,
            self::Active, self::PastDue, self::Suspended, self::Canceled, self::Blocked => true,
        };
    }

    public function allowsWrites(): bool
    {
        return match ($this) {
            self::Trial, self::Active, self::PastDue => true,
            self::TrialExpired, self::Suspended, self::Canceled, self::Blocked => false,
        };
    }

    public function allowsReads(): bool
    {
        return match ($this) {
            self::Trial, self::TrialExpired, self::Active, self::PastDue, self::Suspended, self::Canceled => true,
            self::Blocked => false,
        };
    }

    public function denialCode(): ?string
    {
        return match ($this) {
            self::Trial, self::Active, self::PastDue => null,
            self::TrialExpired => 'TRIAL_EXPIRED',
            self::Suspended, self::Canceled => 'SUBSCRIPTION_INACTIVE',
            self::Blocked => 'CLINIC_ACCESS_BLOCKED',
        };
    }

    public function losesFounderPricing(): bool
    {
        return match ($this) {
            self::Trial, self::TrialExpired, self::Active, self::PastDue => false,
            self::Suspended, self::Canceled, self::Blocked => true,
        };
    }

    public static function followingSubscription(): array
    {
        return array_values(array_filter(self::cases(), fn (self $status): bool => $status->followsSubscription()));
    }
}
