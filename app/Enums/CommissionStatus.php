<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Estado da comissão dentro do período de competência. Os valores são os
 * mesmos persistidos na coluna `commissions.status`. O fechamento do período é
 * irreversível: `paid` não volta para `open`.
 */
enum CommissionStatus: string
{
    case Open = 'open';

    case Paid = 'paid';

    /**
     * A comissão ainda entra no fechamento do período — é o que o
     * `closePeriod()` recolhe e o que sustenta o `period_status` do extrato.
     */
    public function isOpen(): bool
    {
        return match ($this) {
            self::Open => true,
            self::Paid => false,
        };
    }
}
