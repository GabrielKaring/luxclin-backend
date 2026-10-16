<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentConfirmation: string
{
    case Activation = 'activation';

    case Reactivation = 'reactivation';

    case Regularization = 'regularization';

    case IntervalSwitch = 'interval_switch';

    case Renewal = 'renewal';

    case RenewalWithNewPlan = 'renewal_with_new_plan';

    case Upgrade = 'upgrade';

    public static function ofCheckout(CheckoutPurpose $purpose): self
    {
        return match ($purpose) {
            CheckoutPurpose::New => self::Activation,
            CheckoutPurpose::Reactivation => self::Reactivation,
            CheckoutPurpose::Regularization => self::Regularization,
            CheckoutPurpose::IntervalSwitch => self::IntervalSwitch,
            CheckoutPurpose::UpgradeCharge => self::Upgrade,
        };
    }
}
