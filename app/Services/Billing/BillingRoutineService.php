<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\BillingNoticeEntry;
use App\DTOs\Billing\BillingRoutineEntry;
use App\DTOs\Billing\BillingRoutineReport;
use App\Enums\NoticeDelivery;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;
use App\Repositories\Contracts\BillingWebhookEventRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Services\Clinic\ClinicAccessService;
use App\Services\Clinic\ClinicTrialService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class BillingRoutineService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicAccessService $access,
        private readonly BillingAuditRepositoryInterface $audit,
        private readonly ClinicTrialService $trials,
        private readonly CheckoutService $checkouts,
        private readonly BillingWebhookEventRepositoryInterface $webhookEvents,
        private readonly ScheduledPlanChangeService $scheduledChanges,
        private readonly BillingNoticeService $notices,
    ) {}

    public function run(): BillingRoutineReport
    {
        $now = CarbonImmutable::now();
        $entries = [];
        $failed = [];
        $retried = $this->retryPendingNotices($now);
        $notices = $retried ?? [];

        foreach ($this->clinics->idsFollowingSubscription() as $clinicId) {
            try {
                $entry = $this->process($clinicId, $now);
            } catch (Throwable $e) {
                Log::error('A rotina da assinatura falhou numa clínica.', [
                    'clinic_id' => $clinicId,
                    'exception' => $e,
                ]);

                $failed[] = $clinicId;

                continue;
            }

            if ($entry !== null) {
                $entries[] = $entry;
            }

            $notice = $this->sendDueNotice($clinicId, $now);

            if ($notice !== null) {
                $notices[] = $notice;
            }
        }

        $discarded = [];

        foreach ($this->trials->idsDueForPurge($now) as $clinicId) {
            try {
                if ($this->checkouts->discardPendingOfPurgeable($clinicId, $now)) {
                    $discarded[] = $clinicId;
                }
            } catch (Throwable $e) {
                Log::error('A rotina da assinatura não descartou o checkout pendente de uma clínica a eliminar.', [
                    'clinic_id' => $clinicId,
                    'exception' => $e,
                ]);

                $failed[] = $clinicId;
            }
        }

        $pruned = $this->webhookEvents->prunePayloadsReceivedBefore(
            $now->subDays((int) config('billing.webhook.payload_retention_days')),
        );

        return new BillingRoutineReport($entries, $failed, $discarded, $pruned, $notices, $retried === null);
    }

    private function retryPendingNotices(CarbonInterface $now): ?array
    {
        try {
            return $this->notices->retryPending($now);
        } catch (Throwable $e) {
            Log::error('A rotina da assinatura não conseguiu tentar de novo os avisos por e-mail pendentes.', [
                'exception' => $e,
            ]);

            return null;
        }
    }

    private function sendDueNotice(string $clinicId, CarbonInterface $now): ?BillingNoticeEntry
    {
        try {
            return $this->notices->sendDue($clinicId, $now);
        } catch (Throwable $e) {
            Log::error('A rotina da assinatura não conseguiu decidir o aviso por e-mail de uma clínica.', [
                'clinic_id' => $clinicId,
                'exception' => $e,
            ]);

            return new BillingNoticeEntry($clinicId, null, NoticeDelivery::Failed);
        }
    }

    private function process(string $clinicId, CarbonInterface $now): ?BillingRoutineEntry
    {
        return DB::transaction(function () use ($clinicId, $now): ?BillingRoutineEntry {
            $clinic = $this->clinics->findForUpdate($clinicId);

            if ($clinic === null || ! $clinic->access_status->followsSubscription()) {
                return null;
            }

            $subscription = $this->access->subscriptionOf($clinic);
            $downgraded = $subscription === null ? null : $this->scheduledChanges->applyIfDue($clinic, $subscription, $now);
            $subscription = $downgraded ?? $subscription;
            $clinic = $downgraded === null ? $clinic : ($this->clinics->find($clinicId) ?? $clinic);
            $from = $clinic->access_status;
            $to = $this->access->statusAt($clinic, $subscription, $now);
            $removeFounderPricing = $clinic->founder_pricing === true && $to->losesFounderPricing();

            if ($from === $to && ! $removeFounderPricing && $downgraded === null) {
                return null;
            }

            if ($from !== $to) {
                $clinic = $this->clinics->update($clinic, ['access_status' => $to]);
                $this->audit->recordAccessChange($clinic, $from, $subscription);
            }

            if ($removeFounderPricing) {
                $clinic = $this->clinics->update($clinic, ['founder_pricing' => false]);
                $this->audit->recordFounderPricingRemoved($clinic, $subscription);
            }

            return new BillingRoutineEntry($clinicId, $from, $to, $removeFounderPricing, $downgraded?->plan);
        });
    }
}
