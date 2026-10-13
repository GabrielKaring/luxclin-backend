<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\SubscriptionStatus;
use App\Models\BillingPayment;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class ClinicSubscriptionRepository implements ClinicSubscriptionRepositoryInterface
{
    public function currentFor(string $clinicId): ?ClinicSubscription
    {
        return ClinicSubscription::query()
            ->withoutGlobalScope('tenant')
            ->where('clinic_id', $clinicId)
            ->where('status', SubscriptionStatus::Active)
            ->first();
    }

    public function currentByClinic(): Collection
    {
        return ClinicSubscription::query()
            ->where('status', SubscriptionStatus::Active)
            ->get()
            ->keyBy('clinic_id');
    }

    public function existsForClinic(string $clinicId): bool
    {
        return ClinicSubscription::query()->where('clinic_id', $clinicId)->exists();
    }

    public function findByGatewayId(string $gatewaySubscriptionId): ?ClinicSubscription
    {
        return ClinicSubscription::query()
            ->withoutGlobalScope('tenant')
            ->where('gateway_subscription_id', $gatewaySubscriptionId)
            ->first();
    }

    public function findActivatedBy(string $gatewayCheckoutId): ?ClinicSubscription
    {
        return ClinicSubscription::query()
            ->withoutGlobalScope('tenant')
            ->whereIn('id', BillingPayment::query()
                ->withoutGlobalScope('tenant')
                ->select('clinic_subscription_id')
                ->where('gateway_checkout_id', $gatewayCheckoutId))
            ->first();
    }

    public function create(array $data): ClinicSubscription
    {
        return ClinicSubscription::query()->create($data);
    }

    public function end(ClinicSubscription $subscription, CarbonInterface $at): ClinicSubscription
    {
        $subscription->update([
            'status' => SubscriptionStatus::Ended,
            'ended_at' => $at,
        ]);

        return $subscription;
    }
}
