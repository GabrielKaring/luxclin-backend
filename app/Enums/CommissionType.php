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
}
