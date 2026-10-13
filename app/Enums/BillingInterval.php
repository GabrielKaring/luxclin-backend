<?php

declare(strict_types=1);

namespace App\Enums;

use Carbon\CarbonInterface;

enum BillingInterval: string
{
    case Monthly = 'monthly';

    case Annual = 'annual';

    public function label(): string
    {
        return match ($this) {
            self::Monthly => 'mensal',
            self::Annual => 'anual',
        };
    }

    public function after(CarbonInterface $start): CarbonInterface
    {
        return match ($this) {
            self::Monthly => $start->copy()->addMonthNoOverflow(),
            self::Annual => $start->copy()->addYearNoOverflow(),
        };
    }

    public function before(CarbonInterface $end): CarbonInterface
    {
        return match ($this) {
            self::Monthly => $end->copy()->subMonthNoOverflow(),
            self::Annual => $end->copy()->subYearNoOverflow(),
        };
    }
}
