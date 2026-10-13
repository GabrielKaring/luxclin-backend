<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\BillingCheckout;
use Carbon\CarbonInterface;

interface BillingCheckoutRepositoryInterface
{
    public function pendingFor(string $clinicId): ?BillingCheckout;

    public function hasPendingFor(string $clinicId): bool;

    public function create(array $data): BillingCheckout;

    public function discard(BillingCheckout $checkout, CarbonInterface $at): BillingCheckout;
}
