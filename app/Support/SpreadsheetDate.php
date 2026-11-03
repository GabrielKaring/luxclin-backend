<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;

final class SpreadsheetDate
{
    private const BRAZILIAN = '#^(\d{1,2})/(\d{1,2})/(\d{4})$#';

    private const ISO = '/^(\d{4})-(\d{2})-(\d{2})$/';

    private const TWO_DIGIT_YEAR = '#^\d{1,2}/\d{1,2}/\d{2}$#';

    public static function parse(string $value): ?CarbonImmutable
    {
        $value = trim($value);

        if (preg_match(self::BRAZILIAN, $value, $parts) === 1) {
            return self::date((int) $parts[3], (int) $parts[2], (int) $parts[1]);
        }

        if (preg_match(self::ISO, $value, $parts) === 1) {
            return self::date((int) $parts[1], (int) $parts[2], (int) $parts[3]);
        }

        return null;
    }

    public static function hasTwoDigitYear(string $value): bool
    {
        return preg_match(self::TWO_DIGIT_YEAR, trim($value)) === 1;
    }

    private static function date(int $year, int $month, int $day): ?CarbonImmutable
    {
        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return CarbonImmutable::create($year, $month, $day);
    }
}
