<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

use App\Models\BillingPayment;

readonly class PaymentReversalResult
{
    public function __construct(
        public BillingPayment $payment,
        public bool $currentSubscriptionReversed,
    ) {}
}
