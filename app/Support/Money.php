<?php

declare(strict_types=1);

namespace App\Support;

class Money
{
    public static function brl(float $amount): string
    {
        return 'R$ '.number_format($amount, 2, ',', '.');
    }

    public static function decimal(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }
}
