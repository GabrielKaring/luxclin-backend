<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\CheckoutStatus;
use App\Models\BillingCheckout;
use App\Repositories\Contracts\BillingCheckoutRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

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

    public function create(array $data): BillingCheckout
    {
        return BillingCheckout::query()->create($data);
    }

    public function discard(BillingCheckout $checkout, CarbonInterface $at): BillingCheckout
    {
        $checkout->update([
            'status' => CheckoutStatus::Discarded,
            'discarded_at' => $at,
        ]);

        return $checkout;
    }

    private function pending(string $clinicId): Builder
    {
        return BillingCheckout::query()
            ->where('clinic_id', $clinicId)
            ->where('status', CheckoutStatus::Pending);
    }
}
