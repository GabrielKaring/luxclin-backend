<?php

declare(strict_types=1);

namespace App\Enums;

enum SubscriptionSyncOutcome: string
{
    case Activated = 'activated';

    case AlreadyApplied = 'already_applied';

    case Unmatched = 'unmatched';

    case Rejected = 'rejected';

    public function webhookStatus(): WebhookEventStatus
    {
        return match ($this) {
            self::Activated, self::AlreadyApplied => WebhookEventStatus::Processed,
            self::Unmatched => WebhookEventStatus::Unmatched,
            self::Rejected => WebhookEventStatus::Rejected,
        };
    }
}
