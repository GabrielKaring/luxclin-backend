<?php

declare(strict_types=1);

namespace App\Enums;

enum PlanChangeKind: string
{
    case Upgrade = 'upgrade';

    case IntervalSwitch = 'interval_switch';

    case Downgrade = 'downgrade';

    case AnnualToMonthly = 'annual_to_monthly';

    case UndoScheduledChange = 'undo_scheduled_change';

    case Unchanged = 'unchanged';
}
