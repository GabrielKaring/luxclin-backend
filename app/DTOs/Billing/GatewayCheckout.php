<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

readonly class GatewayCheckout
{
    public function __construct(
        public string $id,
        public string $url,
    ) {}
}
