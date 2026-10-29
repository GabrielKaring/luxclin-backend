<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AppointmentReminderReason;
use App\Enums\AppointmentReminderStatus;
use App\Models\Appointment;
use App\Models\AppointmentReminder;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AppointmentReminder>
 */
class AppointmentReminderFactory extends Factory
{
    protected $model = AppointmentReminder::class;

    public function definition(): array
    {
        return [
            'appointment_id' => Appointment::factory(),
            'clinic_id' => fn (array $attributes): string => Appointment::query()
                ->withoutGlobalScope('tenant')
                ->findOrFail($attributes['appointment_id'])
                ->clinic_id,
            'status' => AppointmentReminderStatus::Queued,
            'reason' => null,
            'token_hash' => null,
            'sent_at' => null,
        ];
    }

    public function sent(): static
    {
        return $this->state(fn (): array => [
            'status' => AppointmentReminderStatus::Sent,
            'sent_at' => now(),
        ]);
    }

    public function notSent(AppointmentReminderReason $reason): static
    {
        return $this->state(fn (): array => [
            'status' => AppointmentReminderStatus::NotSent,
            'reason' => $reason,
        ]);
    }
}
