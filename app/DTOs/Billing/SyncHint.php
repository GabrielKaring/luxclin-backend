<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

readonly class SyncHint
{
    public function __construct(
        public ?string $subscriptionId = null,
        public ?string $paymentId = null,
    ) {}

    // O pagamento do evento é o da assinatura do evento: não serve para outra.
    public function paymentOf(string $subscriptionId): ?string
    {
        return $this->subscriptionId === $subscriptionId ? $this->paymentId : null;
    }
}
