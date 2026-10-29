<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\DTOs\Appointment\ReminderRunReport;
use App\Enums\AppointmentReminderReason;
use App\Enums\AppointmentReminderStatus;
use App\Enums\AppointmentStatus;
use App\Jobs\SendAppointmentReminder;
use App\Models\Appointment;
use App\Models\AppointmentReminder;
use App\Models\Clinic;
use App\Notifications\AppointmentReminderNotification;
use App\Repositories\Contracts\AppointmentReminderRepositoryInterface;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Services\Clinic\ClinicAccessService;
use App\Services\Mail\DeliverabilityGuard;
use App\Services\Mail\MailUsageCounter;
use App\Services\Mail\ReminderBudget;
use App\Support\DayPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as Notifier;
use Illuminate\Support\Str;
use Throwable;

class AppointmentReminderService
{
    private const TOKEN_LENGTH = 64;

    // Checar o orçamento, enviar e contar acontecem juntos: dois workers não gastam a mesma folga.
    private const BUDGET_LOCK = 'appointment-reminder-budget';

    private const BUDGET_LOCK_SECONDS = 45;

    private const BUDGET_LOCK_WAIT_SECONDS = 30;

    private const QUOTA_ALERT_PREFIX = 'appointment-reminder-quota-exhausted:';

    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly AppointmentReminderRepositoryInterface $reminders,
        private readonly ClinicAccessService $access,
        private readonly DeliverabilityGuard $deliverability,
        private readonly ReminderBudget $budget,
    ) {}

    public function scheduleForTomorrow(CarbonImmutable $now): ReminderRunReport
    {
        $failedClinics = 0;
        $due = collect();

        foreach ($this->clinics->withAppointmentReminderOn() as $clinic) {
            try {
                $due = $due->concat($this->dueTomorrow($clinic, $now));
            } catch (Throwable $e) {
                $failedClinics++;
                Log::error('A rotina de lembretes falhou ao listar os atendimentos de uma clínica.', [
                    'clinic_id' => $clinic->id,
                    'exception' => $e,
                ]);
            }
        }

        $queued = $notSent = $failed = 0;

        foreach ($due->sortBy(fn (Appointment $appointment): int => $appointment->starts_at->getTimestamp())->values() as $appointment) {
            try {
                match ($this->mark($appointment)) {
                    AppointmentReminderStatus::Queued => $queued++,
                    AppointmentReminderStatus::NotSent => $notSent++,
                    AppointmentReminderStatus::Sent, null => null,
                };
            } catch (Throwable $e) {
                $failed++;
                Log::error('A rotina de lembretes falhou ao marcar um atendimento.', [
                    'appointment_id' => $appointment->id,
                    'exception' => $e,
                ]);
            }
        }

        return new ReminderRunReport($queued, $notSent, $failed, $failedClinics);
    }

    public function deliver(string $reminderId): void
    {
        Cache::lock(self::BUDGET_LOCK, self::BUDGET_LOCK_SECONDS)
            ->block(self::BUDGET_LOCK_WAIT_SECONDS, fn () => $this->deliverHoldingBudget($reminderId));
    }

    public function markDeliveryFailed(string $reminderId): void
    {
        $reminder = $this->reminders->find($reminderId);

        if ($reminder !== null) {
            $this->reminders->markNotSent($reminder, AppointmentReminderReason::DeliveryFailed);
        }
    }

    /**
     * @return Collection<int, Appointment>
     */
    private function dueTomorrow(Clinic $clinic, CarbonImmutable $now): Collection
    {
        if (! $this->access->allowsWrites($clinic)) {
            return collect();
        }

        $tomorrow = $this->tomorrowFor($clinic, $now);

        return $this->appointments->pendingStartingBetween($clinic->id, $tomorrow->start, $tomorrow->end());
    }

    private function tomorrowFor(Clinic $clinic, CarbonImmutable $now): DayPeriod
    {
        return DayPeriod::on($now->setTimezone($clinic->timezone)->addDay()->format('Y-m-d'), $clinic->timezone);
    }

    // Null quando o atendimento já tinha marca: a rotina rodada de novo no dia não manda outra vez.
    private function mark(Appointment $appointment): ?AppointmentReminderStatus
    {
        $reason = $this->undeliverableReason($this->recipientOf($appointment));
        $status = $reason === null ? AppointmentReminderStatus::Queued : AppointmentReminderStatus::NotSent;
        $id = $this->reminders->createUnlessExists($appointment->clinic_id, $appointment->id, $status, $reason);

        if ($id === null) {
            return null;
        }

        if ($status === AppointmentReminderStatus::Queued) {
            $this->dispatch($id);
        }

        return $status;
    }

    // Sem o job na fila a marca ficaria enfileirada para sempre; apagada, a próxima execução tenta de novo.
    private function dispatch(string $reminderId): void
    {
        try {
            SendAppointmentReminder::dispatch($reminderId);
        } catch (Throwable $e) {
            $this->reminders->delete($reminderId);

            throw $e;
        }
    }

    private function deliverHoldingBudget(string $reminderId): void
    {
        $reminder = $this->reminders->find($reminderId);

        if ($reminder === null || $reminder->status !== AppointmentReminderStatus::Queued) {
            return;
        }

        $appointment = $this->dueAppointmentOrDiscard($reminder);

        if ($appointment === null) {
            return;
        }

        $this->sendOrMarkNotSent($reminder, $appointment);
    }

    // Atendimento que já não vale o lembrete leva a marca embora.
    private function dueAppointmentOrDiscard(AppointmentReminder $reminder): ?Appointment
    {
        $appointment = $this->appointments->findForClinic($reminder->clinic_id, $reminder->appointment_id);

        if ($appointment !== null && $this->stillDue($appointment, CarbonImmutable::now())) {
            return $appointment;
        }

        $this->reminders->delete($reminder->id);

        return null;
    }

    private function sendOrMarkNotSent(AppointmentReminder $reminder, Appointment $appointment): void
    {
        $clinic = $appointment->clinic;
        $email = $this->recipientOf($appointment);
        $reason = $this->undeliverableReason($email);

        if ($reason !== null) {
            $this->reminders->markNotSent($reminder, $reason);

            return;
        }

        if (! $this->budget->allowsAnother()) {
            $this->reminders->markNotSent($reminder, AppointmentReminderReason::QuotaExhausted);
            $this->reportQuotaExhausted();

            return;
        }

        $this->send($reminder, $appointment, $clinic, $email);
    }

    private function send(AppointmentReminder $reminder, Appointment $appointment, Clinic $clinic, string $email): void
    {
        $token = $clinic->notify_appointment_confirmation ? Str::random(self::TOKEN_LENGTH) : null;
        $this->reminders->storeToken($reminder, $token);

        $notification = new AppointmentReminderNotification($clinic->name, $clinic->timezone, $appointment->starts_at, $token, $this->replyToOf($clinic));

        try {
            Notifier::route('mail', $email)->notifyNow($notification);
        } catch (Throwable $e) {
            $notification->failed($e);

            throw $e;
        }

        $this->reminders->markSent($reminder, now());
    }

    private function stillDue(Appointment $appointment, CarbonImmutable $now): bool
    {
        $clinic = $appointment->clinic;

        if ($clinic === null || $appointment->status !== AppointmentStatus::Pending || $appointment->isUnderReview() || ! $clinic->notify_appointment_reminder) {
            return false;
        }

        $tomorrow = $this->tomorrowFor($clinic, $now);

        return $appointment->starts_at->greaterThanOrEqualTo($tomorrow->start)
            && $appointment->starts_at->lessThan($tomorrow->end())
            && $this->access->allowsWrites($clinic);
    }

    // Sem e-mail válido da clínica, vale o Reply-To global.
    private function replyToOf(Clinic $clinic): ?string
    {
        $email = trim((string) $clinic->email);

        return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email;
    }

    private function recipientOf(Appointment $appointment): ?string
    {
        $client = $appointment->client;

        return $client === null || $client->anonymized_at !== null ? null : $client->email;
    }

    private function undeliverableReason(?string $email): ?AppointmentReminderReason
    {
        if ($email === null || $email === '') {
            return AppointmentReminderReason::MissingEmail;
        }

        return $this->deliverability->blocking($email) === null
            ? null
            : AppointmentReminderReason::UndeliverableAddress;
    }

    private function reportQuotaExhausted(): void
    {
        $today = CarbonImmutable::now(MailUsageCounter::TIMEZONE);

        if (! Cache::add(self::QUOTA_ALERT_PREFIX.$today->toDateString(), true, $today->endOfDay())) {
            return;
        }

        Log::error('Cota diária ou mensal de e-mails esgotada: lembretes de atendimento deixaram de sair.', [
            'daily_limit' => config('mail.reminder_budget.daily_limit'),
            'monthly_limit' => config('mail.reminder_budget.monthly_limit'),
        ]);
    }
}
