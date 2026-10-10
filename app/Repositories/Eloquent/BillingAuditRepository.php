<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ActivityLogName;
use App\Enums\BillingActivity;
use App\Enums\ClinicAccessStatus;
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
