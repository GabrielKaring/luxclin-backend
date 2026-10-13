<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Models\BillingPayment;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ClinicSubscriptionRepository implements ClinicSubscriptionRepositoryInterface
{
    public function find(string $id): ?ClinicSubscription
    {
        return ClinicSubscription::query()->withoutGlobalScope('tenant')->find($id);
    }

    public function findForUpdate(string $id): ?ClinicSubscription
    {
        return ClinicSubscription::query()->withoutGlobalScope('tenant')->lockForUpdate()->find($id);
    }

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
        return $this->byGatewayId($gatewaySubscriptionId)->first();
    }

    public function findByGatewayIdForUpdate(string $gatewaySubscriptionId): ?ClinicSubscription
    {
        return $this->byGatewayId($gatewaySubscriptionId)->lockForUpdate()->first();
    }

    public function currentFromGateway(): Collection
    {
        return ClinicSubscription::query()
            ->withoutGlobalScope('tenant')
            ->where('status', SubscriptionStatus::Active)
            ->where('source', SubscriptionSource::Gateway)
            ->whereNotNull('gateway_subscription_id')
            ->orderBy('created_at')
            ->get();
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

    public function update(ClinicSubscription $subscription, array $data): ClinicSubscription
    {
        $subscription->update($data);

        return $subscription;
    }

    public function end(ClinicSubscription $subscription, CarbonInterface $at): ClinicSubscription
    {
        $subscription->update([
            'status' => SubscriptionStatus::Ended,
            'ended_at' => $at,
        ]);

        return $subscription;
    }

    private function byGatewayId(string $gatewaySubscriptionId): Builder
    {
        return ClinicSubscription::query()
            ->withoutGlobalScope('tenant')
            ->where('gateway_subscription_id', $gatewaySubscriptionId);
    }
}
