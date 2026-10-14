<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Clinic;
use App\Support\Cnpj;
use RuntimeException;

class PaymentReversalException extends RuntimeException
{
    public static function clinicNotFound(string $document): self
    {
        return new self('Nenhuma clínica cadastrada com o CNPJ '.Cnpj::format($document).'.');
    }

    public static function noGatewaySubscription(Clinic $clinic): self
    {
        return new self("A clínica {$clinic->name} não tem assinatura paga pelo gateway vigente: não há período pago a estornar.");
    }

    public static function paymentNotFound(Clinic $clinic, ?string $gatewayCheckoutId): self
    {
        return new self($gatewayCheckoutId === null
            ? "A assinatura vigente da clínica {$clinic->name} não tem pagamento registrado."
            : "A clínica {$clinic->name} não tem pagamento registrado do checkout {$gatewayCheckoutId}.");
    }

    public static function alreadyReversed(string $gatewayCheckoutId): self
    {
        return new self("O pagamento do checkout {$gatewayCheckoutId} já foi registrado como reembolso ou contestação.");
    }
}
