<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

use App\Enums\PlanCode;

readonly class SellablePlan
{
    public function __construct(
        public PlanCode $code,
        public bool $recommended,
        public array $prices,
    ) {}
}
