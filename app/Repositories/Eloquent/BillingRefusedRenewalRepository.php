<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\BillingPayment;
use App\Models\BillingRefusedRenewal;
use App\Repositories\Contracts\BillingRefusedRenewalRepositoryInterface;
use Illuminate\Support\Str;

class BillingRefusedRenewalRepository implements BillingRefusedRenewalRepositoryInterface
{
    // A reentrega simultânea do mesmo aviso grava uma vez só, sem erro: o índice único decide.
    public function record(string $clinicId, string $clinicSubscriptionId, string $gatewayCheckoutId): void
    {
        $now = now();

        BillingRefusedRenewal::query()->withoutGlobalScope('tenant')->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'clinic_id' => $clinicId,
            'clinic_subscription_id' => $clinicSubscriptionId,
            'gateway_checkout_id' => $gatewayCheckoutId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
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
