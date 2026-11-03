<?php

declare(strict_types=1);

namespace App\Support;

final class Phone
{
    private const COUNTRY_CODE = '55';

    public static function normalize(?string $phone): ?string
    {
        $phone = (string) $phone;

        if (ScientificNotation::matches($phone)) {
            return null;
        }

        $digits = preg_replace('/\D/', '', $phone) ?? '';

        if (in_array(strlen($digits), [12, 13], true) && str_starts_with($digits, self::COUNTRY_CODE)) {
            $digits = substr($digits, strlen(self::COUNTRY_CODE));
        }

        return match (strlen($digits)) {
            11 => '('.substr($digits, 0, 2).') '.substr($digits, 2, 5).'-'.substr($digits, 7),
            10 => '('.substr($digits, 0, 2).') '.substr($digits, 2, 4).'-'.substr($digits, 6),
            default => null,
        };
    }
}
