<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\CheckoutStatus;
use App\Models\BillingCheckout;
use App\Repositories\Contracts\BillingCheckoutRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class BillingCheckoutRepository implements BillingCheckoutRepositoryInterface
{
    public function pendingFor(string $clinicId): ?BillingCheckout
    {
        return $this->pending($clinicId)->first();
    }

    public function hasPendingFor(string $clinicId): bool
    {
        return $this->pending($clinicId)->withoutGlobalScope('tenant')->exists();
    }

    public function allPending(): Collection
    {
        return BillingCheckout::query()
            ->withoutGlobalScope('tenant')
            ->where('status', CheckoutStatus::Pending)
            ->orderBy('created_at')
            ->get();
    }

    public function create(array $data): BillingCheckout
    {
        return BillingCheckout::query()->create($data);
    }

    public function discard(BillingCheckout $checkout, CarbonInterface $at): bool
    {
        return $this->settle($checkout, ['status' => CheckoutStatus::Discarded, 'discarded_at' => $at]);
    }

    public function findByGatewayId(string $gatewayCheckoutId): ?BillingCheckout
    {
        return $this->byGatewayId($gatewayCheckoutId)->first();
    }

    public function findByGatewayIdForUpdate(string $gatewayCheckoutId): ?BillingCheckout
    {
        return $this->byGatewayId($gatewayCheckoutId)->lockForUpdate()->first();
    }

    public function markPaid(BillingCheckout $checkout): BillingCheckout
    {
        $checkout->update(['status' => CheckoutStatus::Paid]);

        return $checkout;
    }

    public function markRejected(BillingCheckout $checkout): bool
    {
        return $this->settle($checkout, ['status' => CheckoutStatus::Rejected]);
    }

    private function settle(BillingCheckout $checkout, array $attributes): bool
    {
        $settled = $this->byGatewayId($checkout->gateway_checkout_id)
            ->where('status', CheckoutStatus::Pending)
            ->update($attributes) === 1;

        if ($settled) {
            $checkout->forceFill($attributes)->syncOriginal();
        }

        return $settled;
    }

    private function byGatewayId(string $gatewayCheckoutId): Builder
    {
        return BillingCheckout::query()
            ->withoutGlobalScope('tenant')
            ->where('gateway_checkout_id', $gatewayCheckoutId);
    }

    private function pending(string $clinicId): Builder
    {
        return BillingCheckout::query()
            ->where('clinic_id', $clinicId)
            ->where('status', CheckoutStatus::Pending);
    }
}
