<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

readonly class GatewaySubscriptionCheckout
{
    public function __construct(
        public string $id,
        public bool $paid,
        public bool $pending,
        public int $amountCents,
        public ?int $paidAmountCents,
        public string $customerId,
        public array $productIds,
        public ?string $receiptUrl,
    ) {}
}
