<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\ManualSubscriptionGrant;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Exceptions\ManualSubscriptionException;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Support\Cnpj;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class ManualSubscriptionService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly EntitlementService $entitlements,
    ) {}

    public function grant(string $document, ManualSubscriptionGrant $grant): Clinic
    {
        return DB::transaction(function () use ($document, $grant): Clinic {
            $clinic = $this->lockClinic($document);
            $this->grantTo($clinic, $grant);

            return $clinic;
        });
    }

    public function grantTo(Clinic $clinic, ManualSubscriptionGrant $grant): ClinicSubscription
    {
        if ($clinic->access_status->isConvertible()) {
            throw ManualSubscriptionException::clinicInTrial($clinic);
        }

        $current = $this->subscriptions->currentFor($clinic->id);

        if ($current?->source === SubscriptionSource::Gateway) {
            throw ManualSubscriptionException::gatewaySubscriptionActive($clinic);
        }

        $now = now();
        $periodEnd = $this->periodEnd($clinic, $grant->untilDate, $now);

        return $this->entitlements->trackFinancialModuleSince($clinic, function () use ($clinic, $grant, $current, $now, $periodEnd): ClinicSubscription {
            if ($current !== null) {
                $this->subscriptions->end($current, $now);
            }

            return $this->subscriptions->create([
                'clinic_id' => $clinic->id,
                'plan' => $grant->plan,
                'interval' => $grant->interval,
                'source' => SubscriptionSource::Manual,
                'status' => SubscriptionStatus::Active,
                'current_period_start' => $now,
                'current_period_end' => $periodEnd,
            ]);
        });
    }

    public function grantUnlessSubscribed(Clinic $clinic, ManualSubscriptionGrant $grant): void
    {
        if ($this->subscriptions->currentFor($clinic->id) === null) {
            $this->grantTo($clinic, $grant);
        }
    }

    public function revoke(string $document): ClinicSubscription
    {
        return DB::transaction(function () use ($document): ClinicSubscription {
            $clinic = $this->lockClinic($document);
            $current = $this->subscriptions->currentFor($clinic->id);

            if ($current === null || $current->source === SubscriptionSource::Gateway) {
                throw ManualSubscriptionException::noManualSubscription($clinic);
            }

            return $this->entitlements->trackFinancialModuleSince(
                $clinic,
                fn (): ClinicSubscription => $this->subscriptions->end($current, now()),
            );
        });
    }

    public function setFounderPricing(string $document, bool $enabled): Clinic
    {
        return DB::transaction(
            fn (): Clinic => $this->clinics->update($this->lockClinic($document), ['founder_pricing' => $enabled]),
        );
    }

    private function lockClinic(string $document): Clinic
    {
        $document = Cnpj::normalize($document);

        return $this->clinics->findByDocumentForUpdate($document)
            ?? throw ManualSubscriptionException::clinicNotFound($document);
    }

    private function periodEnd(Clinic $clinic, ?string $untilDate, CarbonInterface $now): ?CarbonInterface
    {
        if ($untilDate === null) {
            return null;
        }

        $end = CarbonImmutable::createFromFormat('!Y-m-d', $untilDate, $clinic->timezone)->endOfDay()->utc();

        if ($end->lessThanOrEqualTo($now)) {
            throw ManualSubscriptionException::untilNotInFuture($untilDate);
        }

        return $end;
    }
}
