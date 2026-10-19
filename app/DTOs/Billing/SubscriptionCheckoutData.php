<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

readonly class SubscriptionCheckoutData
{
    public function __construct(
        public string $productId,
        public int $amountCents,
        public string $customerId,
        public string $returnUrl,
        public int $retryAttempts,
        public int $retryEveryDays,
        public array $metadata,
    ) {}
}
