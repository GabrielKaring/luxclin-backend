<?php

declare(strict_types=1);

namespace App\Enums;

enum CheckoutPurpose: string
{
    case New = 'new';

    case IntervalSwitch = 'interval_switch';

    case Reactivation = 'reactivation';

    case UpgradeCharge = 'upgrade_charge';
}
