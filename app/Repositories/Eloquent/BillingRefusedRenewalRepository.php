<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\BillingPayment;
use App\Models\BillingRefusedRenewal;
use App\Repositories\Contracts\BillingRefusedRenewalRepositoryInterface;

class BillingRefusedRenewalRepository implements BillingRefusedRenewalRepositoryInterface
{
    public function record(string $clinicId, string $clinicSubscriptionId, string $gatewayCheckoutId): void
    {
        BillingRefusedRenewal::query()
            ->withoutGlobalScope('tenant')
            ->firstOrCreate(
                ['gateway_checkout_id' => $gatewayCheckoutId],
                ['clinic_id' => $clinicId, 'clinic_subscription_id' => $clinicSubscriptionId],
            );
    }

    // A recusada que depois virou pagamento já é contada como renovação.
    public function countUnpaidOfSubscription(string $clinicSubscriptionId): int
    {
        return BillingRefusedRenewal::query()
            ->withoutGlobalScope('tenant')
            ->where('clinic_subscription_id', $clinicSubscriptionId)
            ->whereNotIn('gateway_checkout_id', BillingPayment::query()
                ->withoutGlobalScope('tenant')
                ->select('gateway_checkout_id')
                ->where('clinic_subscription_id', $clinicSubscriptionId))
            ->count();
    }
}
