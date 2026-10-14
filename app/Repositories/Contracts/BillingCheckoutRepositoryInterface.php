<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\BillingCheckout;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

interface BillingCheckoutRepositoryInterface
{
    public function pendingFor(string $clinicId): ?BillingCheckout;

    public function hasPendingFor(string $clinicId): bool;

    public function allPending(): Collection;

    public function create(array $data): BillingCheckout;

    public function discard(BillingCheckout $checkout, CarbonInterface $at): bool;

    public function findByGatewayId(string $gatewayCheckoutId): ?BillingCheckout;

    public function findByGatewayIdForUpdate(string $gatewayCheckoutId): ?BillingCheckout;

    public function markPaid(BillingCheckout $checkout): BillingCheckout;

    public function markRejected(BillingCheckout $checkout): bool;
}
