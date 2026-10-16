<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

readonly class BillingReconciliationReport
{
    public function __construct(
        public array $entries,
        public array $failedGatewayIds,
    ) {}
}
