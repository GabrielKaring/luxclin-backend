<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

use App\Enums\BillingInterval;

readonly class GatewayProduct
{
    public function __construct(
        public string $id,
        public int $amountCents,
        public ?BillingInterval $interval,
    ) {}
}
