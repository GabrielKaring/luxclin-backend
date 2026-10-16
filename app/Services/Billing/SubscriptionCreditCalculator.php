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
use App\Repositories\Contracts\BillingPriceRepositoryInterface;
use App\Services\Clinic\ClinicTrialService;
use Carbon\CarbonInterface;

class SubscriptionCreditCalculator
{
    public function __construct(
        private readonly BillingPaymentRepositoryInterface $payments,
        private readonly BillingPriceRepositoryInterface $prices,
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

        foreach ($this->paidStretches($current, $price, $start) as [$seconds, $plan, $paidCents]) {
            $credited += $converts && $plan !== $checkout->plan
                ? $this->valuedInPlan($seconds, $current, $paidCents, $price)
                : $seconds;
        }

        return $credited;
    }

    // Com o plano menor já cobrado à espera do fim do período, os dias até esse fim foram pagos no plano
    // maior, pelo último pagamento de período nele (a assinatura já guarda o preço do menor; sem esse
    // pagamento, o preço do catálogo); os seguintes, no menor.
    private function paidStretches(ClinicSubscription $current, BillingPrice $price, CarbonInterface $start): array
    {
        $end = $current->current_period_end;
        $changeAt = $current->scheduled_change_at;

        if (! $this->entitlements->awaitsPeriodEnd($current) || $changeAt === null || $changeAt->lessThanOrEqualTo($start)) {
            return [[(int) $start->diffInSeconds($end), $this->entitlements->planAt($current, $start), $current->amount_cents]];
        }

        $changeAt = $changeAt->min($end);

        return [
            [(int) $start->diffInSeconds($changeAt), $current->plan, $this->paidCentsInPlan($current, $price)],
            [(int) $changeAt->diffInSeconds($end), $current->scheduled_plan, $current->amount_cents],
        ];
    }

    // Em outro plano, os dias pagos no anterior valem os dias do plano novo que o mesmo dinheiro compra,
    // na proporção dos preços dos dois no ciclo da assinatura anterior: reassinar num plano maior não sai
    // como upgrade sem a diferença. Sem esse preço do plano novo no catálogo, valem os mesmos dias.
    private function valuedInPlan(int $seconds, ClinicSubscription $current, ?int $paidCents, BillingPrice $price): int
    {
        $targetCents = $this->sameCycleCents($price->plan, $current, $price);

        if ($targetCents === null || $paidCents === null || $targetCents === 0) {
            return $seconds;
        }

        return intdiv($seconds * $paidCents, $targetCents);
    }

    private function paidCentsInPlan(ClinicSubscription $current, BillingPrice $price): ?int
    {
        $paid = $current->interval === null ? null : $this->payments->latestPeriodAmountInPlan($current->id, $current->plan, $current->interval);

        return $paid ?? $this->sameCycleCents($current->plan, $current, $price);
    }

    private function sameCycleCents(PlanCode $plan, ClinicSubscription $current, BillingPrice $price): ?int
    {
        return $current->interval === null ? null : $this->prices->activeFor($plan, $current->interval, $price->founder)?->amount_cents;
    }
}
