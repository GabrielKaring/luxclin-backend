<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

readonly class GatewayPlanChange
{
    public function __construct(
        public string $subscriptionId,
        public string $pendingUpdateId,
        public ?string $changeSource,
        public ?string $status,
        public ?string $productId,
    ) {}
}
