<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentReversal: string
{
    case Refund = 'refund';

    case Chargeback = 'chargeback';
}
