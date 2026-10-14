<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentMethod: string
{
    case Card = 'card';

    case Pix = 'pix';

    public function label(): string
    {
        return match ($this) {
            self::Card => 'Cartão de crédito',
            self::Pix => 'Pix',
        };
    }
}
