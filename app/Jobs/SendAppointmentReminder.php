<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Appointment\AppointmentReminderService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SendAppointmentReminder implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $reminderId,
    ) {}

    public function handle(AppointmentReminderService $reminders): void
    {
        $reminders->deliver($this->reminderId);
    }

    public function failed(Throwable $e): void
    {
        app(AppointmentReminderService::class)->markDeliveryFailed($this->reminderId);
    }
}
