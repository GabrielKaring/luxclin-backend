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

    case CancellationRequested = 'cancellation_requested';

    case PaymentRefunded = 'payment_refunded';

    case PaymentChargedBack = 'payment_charged_back';

    case PlanUpgraded = 'plan_upgraded';

    case PlanChangeScheduled = 'plan_change_scheduled';

    case ScheduledPlanChangeUndone = 'scheduled_plan_change_undone';

    case ScheduledPlanChangeApplied = 'scheduled_plan_change_applied';

    case ScheduledPlanChangePostponed = 'scheduled_plan_change_postponed';

    case GatewayPlanChangeRequested = 'gateway_plan_change_requested';

    case GatewayPlanChangeConfirmed = 'gateway_plan_change_confirmed';
}
