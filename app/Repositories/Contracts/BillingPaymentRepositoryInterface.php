<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\BillingInterval;
use App\Enums\PaymentReversal;
use App\Enums\PlanCode;
use App\Models\BillingPayment;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

interface BillingPaymentRepositoryInterface
{
    public function create(array $data): BillingPayment;

    public function existsForClinic(string $clinicId): bool;

    public function latestForClinic(string $clinicId): Collection;

    public function attachGatewayPaymentId(string $gatewayCheckoutId, string $gatewayPaymentId): void;

    public function findByGatewayCheckoutId(string $gatewayCheckoutId): ?BillingPayment;

    public function existsForGatewayPayment(string $gatewayPaymentId): bool;

    public function countRenewalsOfSubscription(string $clinicSubscriptionId): int;

    public function latestOfSubscriptionForUpdate(string $clinicSubscriptionId): ?BillingPayment;

    public function latestPeriodAmountInPlan(string $clinicSubscriptionId, PlanCode $plan, BillingInterval $interval): ?int;

    public function findOfClinicForUpdate(string $clinicId, string $gatewayCheckoutId): ?BillingPayment;

    public function markReversed(BillingPayment $payment, PaymentReversal $reversal, CarbonInterface $at): BillingPayment;
}
