<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\BillingPayment;
use Illuminate\Support\Collection;

interface BillingPaymentRepositoryInterface
{
    public function create(array $data): BillingPayment;

    public function existsForClinic(string $clinicId): bool;

    public function latestForClinic(string $clinicId): Collection;

    public function attachGatewayPaymentId(string $gatewayCheckoutId, string $gatewayPaymentId): void;
}
