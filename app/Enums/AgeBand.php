<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Faixas etárias da feature store.
 */
enum AgeBand: int
{
    case Under18 = 0;

    case From18To24 = 18;

    case From25To34 = 25;

    case From35To44 = 35;

    case From45To54 = 45;

    case From55To64 = 55;

    case From65Up = 65;

    public static function forAge(int $years): self
    {
        return match (true) {
            $years >= 65 => self::From65Up,
            $years >= 55 => self::From55To64,
            $years >= 45 => self::From45To54,
            $years >= 35 => self::From35To44,
            $years >= 25 => self::From25To34,
            $years >= 18 => self::From18To24,
            default => self::Under18,
        };
    }
}
