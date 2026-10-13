<?php

declare(strict_types=1);

namespace App\Enums;

enum SubscriptionSyncOutcome: string
{
    case Activated = 'activated';

    case AlreadyApplied = 'already_applied';

    case Renewed = 'renewed';

    case Upgraded = 'upgraded';

    case Recorded = 'recorded';

    case Unmatched = 'unmatched';

    case Rejected = 'rejected';

    public function webhookStatus(): WebhookEventStatus
    {
        return match ($this) {
            self::Activated, self::AlreadyApplied, self::Renewed, self::Upgraded, self::Recorded => WebhookEventStatus::Processed,
            self::Unmatched => WebhookEventStatus::Unmatched,
            self::Rejected => WebhookEventStatus::Rejected,
        };
    }
}
