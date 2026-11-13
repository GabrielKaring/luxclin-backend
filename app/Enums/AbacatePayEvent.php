<?php

declare(strict_types=1);

namespace App\Enums;

enum AbacatePayEvent: string
{
    case SubscriptionCompleted = 'subscription.completed';

    case CheckoutCompleted = 'checkout.completed';

    case SubscriptionRenewed = 'subscription.renewed';

    case SubscriptionPaymentFailed = 'subscription.payment_failed';

    case SubscriptionCancelled = 'subscription.cancelled';

    case SubscriptionPlanChanged = 'subscription.plan_changed';

    case CheckoutRefunded = 'checkout.refunded';

    case CheckoutDisputed = 'checkout.disputed';
}
