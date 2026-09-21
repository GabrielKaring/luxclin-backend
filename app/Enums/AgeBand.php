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

    /**
     * Rótulo textual da faixa, que é como ela trafega no contrato do agregado de
     * propensão. O ML_AGE_BANDS do serviço de ML é um subconjunto destes.
     */
    public function label(): string
    {
        return match ($this) {
            self::Under18 => '0-17',
            self::From18To24 => '18-24',
            self::From25To34 => '25-34',
            self::From35To44 => '35-44',
            self::From45To54 => '45-54',
            self::From55To64 => '55-64',
            self::From65Up => '65+',
        };
    }

    /**
     * @return list<string>
     */
    public static function labels(): array
    {
        return array_map(fn (self $band): string => $band->label(), self::cases());
    }

    public static function fromLabel(string $label): ?self
    {
        foreach (self::cases() as $band) {
            if ($band->label() === $label) {
                return $band;
            }
        }

        return null;
    }
}
