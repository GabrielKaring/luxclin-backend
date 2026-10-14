<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

use App\Enums\SubscriptionSyncOutcome;

readonly class BillingReconciliationEntry
{
    public function __construct(
        public string $clinicId,
        public string $gatewayId,
        public SubscriptionSyncOutcome $outcome,
    ) {}
}
