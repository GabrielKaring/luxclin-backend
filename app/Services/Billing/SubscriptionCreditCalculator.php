<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\CheckoutPurpose;
use App\Enums\PlanCode;
use App\Enums\SubscriptionSource;
use App\Models\BillingCheckout;
use App\Models\BillingPrice;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\BillingPaymentRepositoryInterface;
use App\Services\Clinic\ClinicTrialService;
use Carbon\CarbonInterface;

class SubscriptionCreditCalculator
{
    public function __construct(
        private readonly BillingPaymentRepositoryInterface $payments,
        private readonly BillingCatalogService $catalog,
        private readonly ClinicTrialService $trials,
        private readonly EntitlementService $entitlements,
    ) {}

    public function creditedSeconds(Clinic $clinic, ?ClinicSubscription $current, BillingCheckout $checkout, BillingPrice $price, CarbonInterface $start): int
    {
        if ($this->trials->isTrialRunning($clinic, $start)) {
            return (int) $start->diffInSeconds($clinic->trial_ends_at);
        }

        if ($current?->source !== SubscriptionSource::Gateway || $current->current_period_end?->greaterThan($start) !== true) {
            return 0;
        }

        $converts = in_array($checkout->purpose, [CheckoutPurpose::IntervalSwitch, CheckoutPurpose::Reactivation], true);
        $credited = 0;

        foreach ($this->paidStretches($clinic, $current, $start) as [$seconds, $plan, $paidCents]) {
            $credited += $converts && $plan !== $checkout->plan
                ? $this->valuedInPlan($clinic, $seconds, $current, $paidCents, $price->plan)
                : $seconds;
        }

        return $credited;
    }

    private function paidStretches(Clinic $clinic, ClinicSubscription $current, CarbonInterface $start): array
    {
        $end = $current->current_period_end;
        $changeAt = $current->scheduled_change_at;

        if (! $this->entitlements->awaitsPeriodEnd($current) || $changeAt === null || $changeAt->lessThanOrEqualTo($start)) {
            return [[(int) $start->diffInSeconds($end), $this->entitlements->planAt($current, $start), $current->amount_cents]];
        }

        $changeAt = $changeAt->min($end);

        return [
            [(int) $start->diffInSeconds($changeAt), $current->plan, $this->paidCentsInPlan($clinic, $current)],
            [(int) $changeAt->diffInSeconds($end), $current->scheduled_plan, $current->amount_cents],
        ];
    }
    
    private function valuedInPlan(Clinic $clinic, int $seconds, ClinicSubscription $current, ?int $paidCents, PlanCode $target): int
    {
        $targetCents = $this->sameCycleCents($clinic, $target, $current);

        if ($targetCents === null || $paidCents === null || $targetCents === 0) {
            return $seconds;
        }

        return intdiv($seconds * $paidCents, $targetCents);
    }

    private function paidCentsInPlan(Clinic $clinic, ClinicSubscription $current): ?int
    {
        $paid = $current->interval === null ? null : $this->payments->latestPeriodAmountInPlan($current->id, $current->plan, $current->interval);

        return $paid ?? $this->sameCycleCents($clinic, $current->plan, $current);
    }

    private function sameCycleCents(Clinic $clinic, PlanCode $plan, ClinicSubscription $current): ?int
    {
        return $current->interval === null ? null : $this->catalog->activePriceFor($clinic, $plan, $current->interval)?->amount_cents;
    }
}
