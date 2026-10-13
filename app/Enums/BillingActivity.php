<?php

declare(strict_types=1);

namespace App\Enums;

enum BillingActivity: string
{
    case AccessChanged = 'access_changed';

    case FounderPricingRemoved = 'founder_pricing_removed';

    case SubscriptionActivated = 'subscription_activated';

    case SubscriptionRenewed = 'subscription_renewed';

    case PaymentFailed = 'payment_failed';

    case SubscriptionCanceled = 'subscription_canceled';

    case PaymentRefunded = 'payment_refunded';

    case PaymentChargedBack = 'payment_charged_back';
}
