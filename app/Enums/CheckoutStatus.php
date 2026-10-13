<?php

declare(strict_types=1);

namespace App\Enums;

enum CheckoutStatus: string
{
    case Pending = 'pending';

    case Discarded = 'discarded';

    case Paid = 'paid';

    case Rejected = 'rejected';
}
