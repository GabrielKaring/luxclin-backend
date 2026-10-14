<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

readonly class BillingRoutineReport
{
    public function __construct(
        public array $entries,
        public array $failedClinicIds,
        public array $discardedCheckoutClinicIds = [],
        public int $prunedWebhookPayloads = 0,
        public array $notices = [],
        public bool $pendingNoticesFailed = false,
    ) {}
}
