<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

readonly class PaidSubscriptionCheckouts
{
    public function __construct(
        public array $ids,
        public array $undatedIds,
    ) {}
}
