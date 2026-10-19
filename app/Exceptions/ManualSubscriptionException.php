<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Clinic;
use App\Support\Cnpj;
use RuntimeException;

class ManualSubscriptionException extends RuntimeException
{
    public static function clinicNotFound(string $document): self
    {
        return new self('Nenhuma clínica cadastrada com o CNPJ '.Cnpj::format($document).'.');
    }

    public static function clinicInTrial(Clinic $clinic): self
    {
        return new self("A clínica {$clinic->name} está em teste gratuito: dê o plano na conversão, com clinic:convert-trial.");
    }

    public static function gatewaySubscriptionActive(Clinic $clinic): self
    {
        return new self("A clínica {$clinic->name} tem assinatura paga ativa no gateway: a concessão manual não a substitui nem a encerra.");
    }

    public static function noManualSubscription(Clinic $clinic): self
    {
        return new self("A clínica {$clinic->name} não tem assinatura manual vigente a revogar.");
    }

    public static function untilNotInFuture(string $date): self
    {
        return new self("A data de fim {$date} já passou: informe uma data a partir de hoje.");
    }
}
