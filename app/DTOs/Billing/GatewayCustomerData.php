<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

readonly class GatewayCustomerData
{
    public function __construct(
        public string $email,
        public string $taxId,
        public string $name,
    ) {}
}
