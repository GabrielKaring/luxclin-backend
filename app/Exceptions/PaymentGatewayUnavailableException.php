<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Support\Str;
use RuntimeException;

class PaymentGatewayUnavailableException extends RuntimeException
{
    private const GATEWAY_ERROR_LIMIT = 200;

    private function __construct(
        string $reason,
        public readonly string $route,
        public readonly ?int $status = null,
        public readonly ?string $gatewayError = null,
        public readonly bool $concurrent = false,
        public readonly bool $awaitingConfirmation = false,
    ) {
        parent::__construct("Gateway de pagamento indisponível em {$route}: {$reason}.");
    }

    public static function notConfigured(string $route): self
    {
        return new self('chave de API não configurada', $route);
    }

    public static function unreachable(string $route): self
    {
        return new self('sem resposta dentro do tempo limite', $route);
    }

    public static function respondedWith(int $status, string $route, mixed $gatewayError): self
    {
        return new self("respondeu {$status}", $route, $status, self::gatewayError($gatewayError));
    }

    public static function malformedBody(string $route): self
    {
        return new self('corpo fora do contrato', $route, 200);
    }

    public static function unexpectedPage(string $route): self
    {
        return new self('lista com mais de uma página, que a leitura não percorre', $route, 200);
    }

    public static function wrongEnvironment(string $route): self
    {
        return new self('resposta de outro ambiente (Dev Mode trocado com produção)', $route, 200);
    }

    public static function productNotSynced(string $externalId): self
    {
        return new self("preço {$externalId} sem produto no gateway (rodar billing:catalog-sync)", 'catalog');
    }

    public static function priceMissing(string $plan, string $interval, bool $founder): self
    {
        $kind = $founder ? 'de fundadora' : 'regular';

        return new self("nenhum preço ativo {$kind} para {$plan} {$interval}", 'catalog');
    }

    public static function checkoutInProgress(string $clinicId): self
    {
        return new self("outro checkout da clínica {$clinicId} ainda em andamento", 'checkout', concurrent: true);
    }

    public static function notConfirmedYet(string $checkoutId): self
    {
        return new self("checkout {$checkoutId} ainda sem pagamento confirmado", 'sync', awaitingConfirmation: true);
    }

    public static function cancellationNotConfirmed(string $subscriptionId): self
    {
        return new self("assinatura {$subscriptionId} ainda ativa na leitura do gateway", 'sync', awaitingConfirmation: true);
    }

    public static function paidWithoutSubscription(string $checkoutId): self
    {
        return new self("checkout {$checkoutId} pago sem assinatura na lista do gateway", 'sync');
    }

    public function context(): array
    {
        return ['route' => $this->route, 'status' => $this->status, 'gateway_error' => $this->gatewayError];
    }

    private static function gatewayError(mixed $error): ?string
    {
        return is_string($error) ? Str::limit($error, self::GATEWAY_ERROR_LIMIT) : null;
    }
}
