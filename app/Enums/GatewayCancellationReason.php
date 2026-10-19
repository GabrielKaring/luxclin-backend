<?php

declare(strict_types=1);

namespace App\Enums;

// O motivo que o gateway informa no cancelamento é texto livre dele: só o que o Luxclin trata vira caso.
enum GatewayCancellationReason: string
{
    case PaymentRetriesExhausted = 'max_payment_retries_exceeded';
}
