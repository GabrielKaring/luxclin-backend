<?php

declare(strict_types=1);

namespace App\Enums;

enum AppointmentActivity: string
{
    case Created = 'created';

    case Rescheduled = 'rescheduled';

    case Confirmed = 'confirmed';

    case CheckedIn = 'checked_in';

    case Completed = 'completed';

    case Cancelled = 'cancelled';

    case NoShow = 'no_show';

    /**
     * Voltar para pendente é a agenda pedindo revisão, não um passo do
     * atendimento, então não vira item do feed.
     */
    public static function fromStatus(AppointmentStatus $status): ?self
    {
        return match ($status) {
            AppointmentStatus::Pending => null,
            AppointmentStatus::Confirmed => self::Confirmed,
            AppointmentStatus::InProgress => self::CheckedIn,
            AppointmentStatus::Completed => self::Completed,
            AppointmentStatus::Cancelled => self::Cancelled,
            AppointmentStatus::NoShow => self::NoShow,
        };
    }

    /**
     * @return list<string>
     */
    public static function statusValuesInFeed(): array
    {
        return array_column(
            array_filter(AppointmentStatus::cases(), fn (AppointmentStatus $status): bool => self::fromStatus($status) !== null),
            'value',
        );
    }
}
