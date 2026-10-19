<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Enums\ClinicAccessStatus;
use App\Enums\ClinicNotice;
use App\Enums\NoticeDelivery;
use App\Enums\TrialRoutineOutcome;
use App\Models\Clinic;
use App\Notifications\TrialEndedNotification;
use App\Notifications\TrialEndingNotification;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Services\Billing\EntitlementService;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Notification;

// Lembretes do fim do teste, com o dia contado no fuso da clínica e o plano indicado pelo uso na hora do
// envio. A clínica que já assinou saiu do teste e não recebe nenhum.
class TrialReminderService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicNoticeService $notices,
        private readonly ClinicTrialService $trials,
        private readonly EntitlementService $entitlements,
    ) {}

    public function idsDueForEndingReminder(CarbonInterface $now): array
    {
        $candidates = $this->clinics->runningTrialIdsEndingBy($now, $now->copy()->addDays($this->farthestReminder() + 1));

        return array_values(array_filter($candidates, function (string $clinicId) use ($now): bool {
            $clinic = $this->clinics->find($clinicId);
            $reminder = $clinic === null ? null : $this->dueReminder($clinic, $now);

            return $reminder !== null && ! $this->notices->marked($clinicId, ClinicNotice::TrialEnding, $this->endingCycle($clinic, $reminder));
        }));
    }

    public function remindEnding(string $clinicId, CarbonInterface $now): TrialRoutineOutcome
    {
        $clinic = $this->clinics->find($clinicId);
        $reminder = $clinic === null ? null : $this->dueReminder($clinic, $now);

        if ($reminder === null) {
            return TrialRoutineOutcome::Unchanged;
        }

        $cycle = $this->endingCycle($clinic, $reminder);

        $delivery = $this->notices->send($clinicId, ClinicNotice::TrialEnding, $cycle, function (Clinic $locked) use ($now, $cycle): ?Notification {
            $reminder = $this->dueReminder($locked, $now);

            if ($reminder === null || $this->endingCycle($locked, $reminder) !== $cycle) {
                return null;
            }

            return new TrialEndingNotification(
                $locked->name,
                $locked->timezone,
                $locked->trial_ends_at,
                $this->daysLeft($locked, $now),
                $this->entitlements->planOf($locked)->recommended,
            );
        });

        return match ($delivery) {
            NoticeDelivery::Sent => TrialRoutineOutcome::Reminded,
            NoticeDelivery::SentToAdmin => TrialRoutineOutcome::RemindedAdmin,
            NoticeDelivery::Skipped => TrialRoutineOutcome::Unchanged,
            NoticeDelivery::Undelivered => TrialRoutineOutcome::ReminderUndelivered,
            NoticeDelivery::Failed => TrialRoutineOutcome::Failed,
        };
    }

    public function notifyEnded(string $clinicId): NoticeDelivery
    {
        $clinic = $this->clinics->find($clinicId);

        if ($clinic?->trial_ends_at === null) {
            return NoticeDelivery::Skipped;
        }

        return $this->notices->send($clinicId, ClinicNotice::TrialEnded, (string) $clinic->trial_ends_at->getTimestamp(), function (Clinic $locked): ?Notification {
            if ($locked->access_status !== ClinicAccessStatus::TrialExpired) {
                return null;
            }

            return new TrialEndedNotification(
                $locked->name,
                $locked->timezone,
                $this->trials->deletionAt($locked),
                $this->entitlements->planOf($locked)->recommended,
            );
        });
    }

    // O marco mais próximo do fim que já chegou: o que a rotina pulou não sai depois do seguinte.
    private function dueReminder(Clinic $clinic, CarbonInterface $now): ?int
    {
        if (! $this->trials->isTrialRunning($clinic, $now) || $clinic->trial_ends_at === null) {
            return null;
        }

        $daysLeft = $this->daysLeft($clinic, $now);
        $reached = array_filter($this->reminderDays(), fn (int $days): bool => $daysLeft <= $days);

        return $reached === [] ? null : min($reached);
    }

    private function daysLeft(Clinic $clinic, CarbonInterface $now): int
    {
        $today = $now->copy()->setTimezone($clinic->timezone)->startOfDay();
        $lastDay = $clinic->trial_ends_at->copy()->setTimezone($clinic->timezone)->startOfDay();

        return (int) $today->diffInDays($lastDay, false);
    }

    private function endingCycle(Clinic $clinic, int $reminder): string
    {
        return $clinic->trial_ends_at->getTimestamp().':'.$reminder;
    }

    private function reminderDays(): array
    {
        return array_map('intval', (array) config('trial.ending_reminder_days'));
    }

    private function farthestReminder(): int
    {
        return max([0, ...$this->reminderDays()]);
    }
}
