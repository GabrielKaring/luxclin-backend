<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\ClinicAccessStatus;
use App\Enums\ClinicNotice;
use App\Enums\SubscriptionSource;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Services\Clinic\ClinicAccess;
use Carbon\CarbonInterface;

// Qual aviso de prazo da régua vale agora, com os dias contados no fuso da clínica.
class BillingNoticeSchedule
{
    public function dueNotice(Clinic $clinic, ClinicSubscription $subscription, ClinicAccess $access, CarbonInterface $now): ?ClinicNotice
    {
        if ($subscription->source !== SubscriptionSource::Gateway || $access->currentPeriodEnd === null) {
            return null;
        }

        $today = $this->localDay($clinic, $now);
        $warnsBlock = $access->blockedAt !== null
            && $today->greaterThanOrEqualTo($this->localDay($clinic, $access->blockedAt)->subDays((int) config('billing.notices.block_warning_days')));

        return match ($access->status) {
            ClinicAccessStatus::Trial, ClinicAccessStatus::TrialExpired, ClinicAccessStatus::Active => null,
            ClinicAccessStatus::PastDue => $today->greaterThanOrEqualTo($this->localDay($clinic, $access->currentPeriodEnd)->addDays((int) config('billing.notices.grace_reminder_days')))
                ? ClinicNotice::GraceReminder
                : null,
            ClinicAccessStatus::Suspended => $warnsBlock ? ClinicNotice::BlockWarning : ClinicNotice::Suspended,
            ClinicAccessStatus::Canceled => $warnsBlock ? ClinicNotice::BlockWarning : ClinicNotice::CancellationEffective,
            ClinicAccessStatus::Blocked => ClinicNotice::Blocked,
        };
    }

    private function localDay(Clinic $clinic, CarbonInterface $at): CarbonInterface
    {
        return $at->copy()->setTimezone($clinic->timezone)->startOfDay();
    }
}
