<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

use App\Enums\OperatorAlertType;
use App\Enums\SubscriptionSyncOutcome;

readonly class SyncDecision
{
    public function __construct(
        public SubscriptionSyncOutcome $outcome,
        public ?string $clinicId = null,
        public ?OperatorAlertType $alert = null,
        public ?string $reason = null,
        public array $cancel = [],
        public array $charging = [],
        public array $replaced = [],
    ) {}
}
