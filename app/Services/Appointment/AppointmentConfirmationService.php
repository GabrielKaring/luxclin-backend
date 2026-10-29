<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\DTOs\Appointment\AppointmentConfirmationData;
use App\Enums\AppointmentConfirmationFailure;
use App\Enums\AppointmentStatus;
use App\Exceptions\AppointmentConfirmationException;
use App\Models\Appointment;
use App\Repositories\Contracts\AppointmentReminderRepositoryInterface;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Facades\CauserResolver;

class AppointmentConfirmationService
{
    public function __construct(
        private readonly AppointmentReminderRepositoryInterface $reminders,
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly AppointmentSchedulingService $scheduling,
    ) {}

    /**
     * @throws AppointmentConfirmationException
     */
    public function show(string $token): AppointmentConfirmationData
    {
        $appointment = $this->appointmentFor($token, lock: false);
        $this->assertLinkUsable($appointment);

        return $this->data($appointment);
    }

    /**
     * @throws AppointmentConfirmationException
     */
    public function confirm(string $token): AppointmentConfirmationData
    {
        return DB::transaction(function () use ($token): AppointmentConfirmationData {
            $appointment = $this->appointmentFor($token, lock: true);

            if ($this->assertLinkUsable($appointment)) {
                return $this->data($appointment, alreadyConfirmed: true);
            }

            return $this->data($this->confirmAsClient($appointment), alreadyConfirmed: false);
        });
    }

    private function appointmentFor(string $token, bool $lock): Appointment
    {
        $reminder = $this->reminders->findByToken($token);
        $appointment = $reminder === null
            ? null
            : $this->appointments->findForClinicIgnoringViewer($reminder->clinic_id, $reminder->appointment_id, $lock);

        return $appointment ?? throw new AppointmentConfirmationException(AppointmentConfirmationFailure::LINK_INVALID);
    }

    /**
     * O link vale até o início atual do atendimento; o já confirmado responde antes da expiração.
     *
     * @return bool se o atendimento já estava confirmado
     *
     * @throws AppointmentConfirmationException
     */
    private function assertLinkUsable(Appointment $appointment): bool
    {
        return match ($appointment->status) {
            AppointmentStatus::Cancelled => throw new AppointmentConfirmationException(AppointmentConfirmationFailure::APPOINTMENT_CANCELLED),
            AppointmentStatus::Confirmed => true,
            AppointmentStatus::InProgress,
            AppointmentStatus::Completed,
            AppointmentStatus::NoShow => throw new AppointmentConfirmationException(AppointmentConfirmationFailure::LINK_EXPIRED),
            AppointmentStatus::Pending => $this->assertPendingConfirmable($appointment),
        };
    }

    /**
     * @return false o pendente nunca está confirmado
     *
     * @throws AppointmentConfirmationException
     */
    private function assertPendingConfirmable(Appointment $appointment): bool
    {
        if (now()->greaterThanOrEqualTo($appointment->starts_at)) {
            throw new AppointmentConfirmationException(AppointmentConfirmationFailure::LINK_EXPIRED);
        }

        if ($appointment->isUnderReview()) {
            throw new AppointmentConfirmationException(AppointmentConfirmationFailure::UNDER_REVIEW);
        }

        return false;
    }

    private function confirmAsClient(Appointment $appointment): Appointment
    {
        CauserResolver::setCauser($appointment->client);

        try {
            return $this->scheduling->applyConfirmation($appointment);
        } finally {
            CauserResolver::setCauser(null);
        }
    }

    private function data(Appointment $appointment, ?bool $alreadyConfirmed = null): AppointmentConfirmationData
    {
        $clinic = $appointment->clinic;

        return new AppointmentConfirmationData(
            status: $appointment->status,
            startsAt: $appointment->starts_at->toImmutable(),
            timezone: $clinic->timezone,
            clinicName: $clinic->name,
            alreadyConfirmed: $alreadyConfirmed,
        );
    }
}
