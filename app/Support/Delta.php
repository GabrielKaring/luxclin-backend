<?php

declare(strict_types=1);

namespace App\Support;

final class Delta
{
    /**
     * Sair de zero não tem variação definida: o anterior zerado devolve nulo.
     */
    public static function percent(float $current, float $previous): ?int
    {
        return $previous === 0.0
            ? null
            : (int) round((($current - $previous) / $previous) * 100);
    }

    public static function points(?int $current, ?int $previous): ?int
    {
        return $current === null || $previous === null ? null : $current - $previous;
    }
}
