<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

use App\Enums\BillingInterval;

readonly class GatewayProductData
{
    public function __construct(
        public string $externalId,
        public string $name,
        public int $amountCents,
        public ?BillingInterval $interval,
    ) {}
}
