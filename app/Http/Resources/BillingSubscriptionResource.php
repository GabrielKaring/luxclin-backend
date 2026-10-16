<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BillingSubscriptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $pending = $this->pendingCheckout;

        return [
            'plan' => $this->plan->value,
            'interval' => $this->interval?->value,
            'status' => $this->status->value,
            'current_period_end' => $this->currentPeriodEnd?->toISOString(),
            'cancel_at_period_end' => $this->cancelAtPeriodEnd,
            'scheduled_change' => $this->scheduledChange === null
                ? null
                : (new ScheduledPlanChangeResource($this->scheduledChange))->resolve($request),
            'payments' => BillingPaymentResource::collection($this->payments)->resolve($request),
            'pending_checkout' => $pending === null ? null : [
                'checkout_url' => $pending->url,
                'plan' => $pending->plan->value,
                'interval' => $pending->interval->value,
                'created_at' => $pending->created_at->toISOString(),
            ],
        ];
    }
}
