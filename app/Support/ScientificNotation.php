<?php

declare(strict_types=1);

namespace App\Support;

final class ScientificNotation
{
    public static function matches(string $value): bool
    {
        return preg_match('/\d[eE][+-]?\d/', $value) === 1;
    }
}
