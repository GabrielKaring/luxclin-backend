<?php

declare(strict_types=1);

namespace App\Support;

class Percent
{
    public static function format(float $rate): string
    {
        return rtrim(rtrim(number_format($rate, 2, ',', ''), '0'), ',').'%';
    }
}
