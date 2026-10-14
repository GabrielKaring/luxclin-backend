<?php

declare(strict_types=1);

namespace App\Enums;

enum CheckoutPurpose: string
{
    case New = 'new';

    case IntervalSwitch = 'interval_switch';

    case Reactivation = 'reactivation';

    // Substitui a assinatura em atraso que ainda está viva no gateway: a antiga só é cancelada depois da nova paga.
    case Regularization = 'regularization';

    case UpgradeCharge = 'upgrade_charge';

    // A cobrança avulsa (diferença do upgrade) não gera assinatura no gateway.
    public function chargesOnce(): bool
    {
        return match ($this) {
            self::UpgradeCharge => true,
            self::New, self::IntervalSwitch, self::Reactivation, self::Regularization => false,
        };
    }
}
