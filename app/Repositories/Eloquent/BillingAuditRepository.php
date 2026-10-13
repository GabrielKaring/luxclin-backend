<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ActivityLogName;
use App\Enums\BillingActivity;
use App\Enums\ClinicAccessStatus;
use App\Models\BillingPayment;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;

class BillingAuditRepository implements BillingAuditRepositoryInterface
{
    public function recordAccessChange(Clinic $clinic, ClinicAccessStatus $from, ?ClinicSubscription $subscription): void
    {
        $this->record($clinic, BillingActivity::AccessChanged, $subscription, [
            'old' => $from->value,
            'new' => $clinic->access_status->value,
        ]);
    }

    public function recordFounderPricingRemoved(Clinic $clinic, ?ClinicSubscription $subscription): void
    {
        $this->record($clinic, BillingActivity::FounderPricingRemoved, $subscription, [
            'access_status' => $clinic->access_status->value,
        ]);
    }

    public function recordSubscriptionActivated(Clinic $clinic, ClinicAccessStatus $from, ClinicSubscription $subscription, BillingPayment $payment, int $creditedSeconds): void
    {
        $this->record($clinic, BillingActivity::SubscriptionActivated, $subscription, [
            'old' => $from->value,
            'new' => $clinic->access_status->value,
            'plan' => $subscription->plan->value,
            'interval' => $subscription->interval?->value,
            'gateway_subscription_id' => $subscription->gateway_subscription_id,
            'gateway_checkout_id' => $payment->gateway_checkout_id,
            'payment_id' => $payment->id,
            'amount_cents' => $payment->amount_cents,
            'credited_seconds' => $creditedSeconds,
        ]);
    }

    private function record(Clinic $clinic, BillingActivity $activity, ?ClinicSubscription $subscription, array $properties): void
    {
        activity()
            ->useLog(ActivityLogName::Billing->value)
            ->performedOn($clinic)
            ->withProperties([
                ...$properties,
                'subscription_id' => $subscription?->id,
                'current_period_end' => $subscription?->current_period_end?->toISOString(),
                'canceled_at' => $subscription?->canceled_at?->toISOString(),
            ])
            ->log($activity->value);
    }
}
