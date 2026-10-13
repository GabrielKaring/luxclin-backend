<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

use App\Enums\PaymentMethod;
use Carbon\CarbonImmutable;

readonly class GatewaySubscription
{
    public function __construct(
        public string $id,
        public ?string $checkoutId,
        public string $customerId,
        public int $amountCents,
        public bool $active,
        public ?PaymentMethod $method,
        public CarbonImmutable $createdAt,
    ) {}
}
