<?php

declare(strict_types=1);

namespace App\Enums;

enum AppointmentReminderReason: string
{
    case QuotaExhausted = 'quota_exhausted';
    case MissingEmail = 'missing_email';
    case UndeliverableAddress = 'undeliverable_address';
    case DeliveryFailed = 'delivery_failed';
}
