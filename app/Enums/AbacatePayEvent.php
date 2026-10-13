<?php

declare(strict_types=1);

namespace App\Enums;

enum AbacatePayEvent: string
{
    case SubscriptionCompleted = 'subscription.completed';

    case CheckoutCompleted = 'checkout.completed';
}
