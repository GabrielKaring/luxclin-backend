<?php

declare(strict_types=1);

namespace App\Enums;

enum FeatureName: string
{
    case AgeBandYears = 'age_band_years';

    case AppointmentsCountLifetime = 'appointments_count_lifetime';

    case AppointmentsCount365d = 'appointments_count_365d';

    case CompletedAppointmentsCountLifetime = 'completed_appointments_count_lifetime';

    case DaysSinceLastAppointment = 'days_since_last_appointment';

    case AvgDaysBetweenAppointments365d = 'avg_days_between_appointments_365d';

    case AvgTicket365d = 'avg_ticket_365d';

    case Revenue365d = 'revenue_365d';

    case DistinctProceduresLifetime = 'distinct_procedures_lifetime';

    public function windowDays(): ?int
    {
        return match ($this) {
            self::AppointmentsCount365d,
            self::AvgDaysBetweenAppointments365d,
            self::AvgTicket365d,
            self::Revenue365d => 365,

            self::AgeBandYears,
            self::AppointmentsCountLifetime,
            self::CompletedAppointmentsCountLifetime,
            self::DaysSinceLastAppointment,
            self::DistinctProceduresLifetime => null,
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
