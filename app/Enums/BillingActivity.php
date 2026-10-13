<?php

declare(strict_types=1);

namespace App\Enums;

enum BillingActivity: string
{
    case AccessChanged = 'access_changed';

    case FounderPricingRemoved = 'founder_pricing_removed';

    case SubscriptionActivated = 'subscription_activated';
}
