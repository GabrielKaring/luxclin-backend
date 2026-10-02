<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Forma de cálculo da comissão. Os valores são os mesmos persistidos em
 * `procedures.commission_type` e no snapshot de `commissions.commission_type`,
 * ambos cobertos pelo enum do Postgres.
 */
enum CommissionType: string
{
    case Percentage = 'percentage';

    case Fixed = 'fixed';

    /**
     * Aplica a comissão sobre o preço praticado no atendimento. O percentual
     * incide sobre o preço; o valor fixo ignora o preço por definição.
     */
    public function applyTo(float $commissionValue, float $price): float
    {
        return match ($this) {
            self::Percentage => round($price * ($commissionValue / 100), 2),
            self::Fixed => round($commissionValue, 2),
        };
    }

    /**
     * @template T
     *
     * @param  callable(float): T  $percent
     * @param  callable(float): T  $money
     * @return T
     */
    public function present(float $commissionValue, callable $percent, callable $money): mixed
    {
        return match ($this) {
            self::Percentage => $percent($commissionValue),
            self::Fixed => $money($commissionValue),
        };
    }
}
