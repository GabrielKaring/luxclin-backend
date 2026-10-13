<?php

declare(strict_types=1);

namespace App\Services\Billing\AbacatePay;

use App\DTOs\Billing\SyncHint;
use App\Enums\AbacatePayEvent;
use App\Enums\OperatorAlertType;
use App\Enums\PaymentProvider;
use App\Enums\WebhookEventStatus;
use App\Models\BillingWebhookEvent;
use App\Repositories\Contracts\BillingPaymentRepositoryInterface;
use App\Repositories\Contracts\BillingWebhookEventRepositoryInterface;
use App\Services\Billing\SubscriptionLifecycleService;
use App\Services\Billing\SubscriptionSynchronizer;
use App\Services\Observability\OperatorAlerter;
use App\Services\Observability\PiiScrubber;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class AbacatePayWebhookService
{
    private const ID_LIMIT = 100;

    private const REASON_LIMIT = 100;

    private const REFUSAL_COUNTER = 'billing-webhook-refusals';

    private const REFUSAL_WINDOW_MINUTES = 15;

    private const REFUSAL_BURST = 5;

    public function __construct(
        private readonly BillingWebhookEventRepositoryInterface $events,
        private readonly SubscriptionSynchronizer $synchronizer,
        private readonly SubscriptionLifecycleService $lifecycle,
        private readonly BillingPaymentRepositoryInterface $payments,
        private readonly OperatorAlerter $alerter,
    ) {}

    // O mesmo id volta com o que já foi decidido; só o recebido e não concluído é tratado de novo.
    public function handle(array $event): WebhookEventStatus
    {
        $checkoutId = $this->idOf($event, 'checkout');
        $inbox = $this->events->receive(PaymentProvider::AbacatePay, $event['id'], $event['event'], $checkoutId, $event);

        if (! $inbox->status->awaitsProcessing()) {
            return $inbox->status;
        }

        if ($event['devMode'] !== (bool) config('services.abacatepay.dev_mode')) {
            Log::warning('Webhook do gateway de pagamento de outro ambiente ignorado (Dev Mode trocado com produção).', [
                'event_id' => $event['id'],
                'type' => $event['event'],
                'dev_mode' => $event['devMode'],
            ]);

            return $this->finish($inbox, WebhookEventStatus::Ignored);
        }

        $type = AbacatePayEvent::tryFrom($event['event']);

        if ($type === null) {
            return $this->finish($inbox, WebhookEventStatus::Ignored);
        }

        $missing = $this->missingIds($type, $event, $checkoutId);

        if ($missing !== []) {
            Log::warning('Webhook de pagamento sem o id que o tipo exige no corpo: recusado.', [
                'event_id' => $event['id'],
                'type' => $event['event'],
                'missing' => implode(', ', $missing),
            ]);

            return $this->finish($inbox, WebhookEventStatus::Rejected);
        }

        try {
            $status = $this->dispatch($type, $event, $checkoutId);
        } catch (Throwable $e) {
            $this->events->finish($inbox, WebhookEventStatus::Failed, PiiScrubber::text($e->getMessage()));

            throw $e;
        }

        return $this->finish($inbox, $status);
    }

    public function reportNotConfigured(): void
    {
        $this->alerter->alert(
            OperatorAlertType::PaymentWebhookNotConfigured,
            PaymentProvider::AbacatePay->value,
            'Webhook do gateway de pagamento recusado com 503: segredo do webhook ou chave pública não configurados. O gateway reentrega por até 18 horas.',
        );
    }

    // Segredo trocado no ambiente recusa toda entrega legítima, e o gateway desiste em 18 h: a sequência de
    // recusas avisa o operador. Sem o contador, não avisa: cada recusa viraria um alerta.
    public function reportRefused(): void
    {
        try {
            Cache::add(self::REFUSAL_COUNTER, 0, now()->addMinutes(self::REFUSAL_WINDOW_MINUTES));
            $refusals = (int) Cache::increment(self::REFUSAL_COUNTER);
        } catch (Throwable) {
            return;
        }

        if ($refusals >= self::REFUSAL_BURST) {
            $this->alerter->alert(
                OperatorAlertType::PaymentWebhookRefused,
                PaymentProvider::AbacatePay->value,
                "Webhook do gateway de pagamento recusado {$refusals} vezes em ".self::REFUSAL_WINDOW_MINUTES.' minutos por segredo ou assinatura inválidos: conferir o segredo do webhook no ambiente e no gateway (ou tentativa de forjar entregas).',
            );
        }
    }

    private function dispatch(AbacatePayEvent $type, array $event, ?string $checkoutId): WebhookEventStatus
    {
        $subscriptionId = $this->idOf($event, 'subscription');

        return match ($type) {
            AbacatePayEvent::SubscriptionCompleted => $this->synchronizer->sync($checkoutId, new SyncHint(
                $subscriptionId,
                $this->idOf($event, 'payment'),
            ))->webhookStatus(),
            AbacatePayEvent::CheckoutCompleted => $this->synchronizer->sync($checkoutId)->webhookStatus(),
            AbacatePayEvent::SubscriptionRenewed => $this->lifecycle->renew(
                $subscriptionId,
                $checkoutId,
                $this->idOf($event, 'payment'),
            )->webhookStatus(),
            AbacatePayEvent::SubscriptionPaymentFailed => $this->lifecycle->recordPaymentFailure(
                $subscriptionId,
                $this->retryNumberOf($event),
                $this->stringOf($event['data']['installmentId'] ?? null, self::ID_LIMIT),
                $event['id'],
            )->webhookStatus(),
            AbacatePayEvent::SubscriptionCancelled => $this->lifecycle->syncCancellation(
                $subscriptionId,
                $this->stringOf($event['data']['subscription']['cancelledDueTo'] ?? null, self::REASON_LIMIT),
            )->webhookStatus(),
            AbacatePayEvent::CheckoutRefunded,
            AbacatePayEvent::CheckoutDisputed => $this->reportReversal($type, $checkoutId),
        };
    }

    private function missingIds(AbacatePayEvent $type, array $event, ?string $checkoutId): array
    {
        $required = match ($type) {
            AbacatePayEvent::SubscriptionCompleted,
            AbacatePayEvent::CheckoutCompleted,
            AbacatePayEvent::CheckoutRefunded,
            AbacatePayEvent::CheckoutDisputed => ['checkout' => $checkoutId],
            AbacatePayEvent::SubscriptionRenewed => ['checkout' => $checkoutId, 'subscription' => $this->idOf($event, 'subscription')],
            AbacatePayEvent::SubscriptionPaymentFailed,
            AbacatePayEvent::SubscriptionCancelled => ['subscription' => $this->idOf($event, 'subscription')],
        };

        return array_keys(array_filter($required, fn (?string $id): bool => $id === null));
    }

    // Reembolso e contestação não têm efeito automático: quem estorna o acesso é o operador, pelo comando.
    private function reportReversal(AbacatePayEvent $type, string $checkoutId): WebhookEventStatus
    {
        $payment = $this->payments->findByGatewayCheckoutId($checkoutId);

        if ($payment?->reversal !== null) {
            return WebhookEventStatus::Ignored;
        }

        $command = match ($type) {
            AbacatePayEvent::CheckoutRefunded => 'billing:refund',
            AbacatePayEvent::CheckoutDisputed => 'billing:chargeback',
        };

        $this->alerter->alert(
            OperatorAlertType::PaymentReversed,
            $checkoutId,
            "Evento {$type->value} recebido do gateway: conferir no painel e, se for de uma clínica, registrar com {$command}.",
            ['clinic_id' => $payment?->clinic_id, 'gateway_checkout_id' => $checkoutId],
        );

        return WebhookEventStatus::Ignored;
    }

    // O payment_failed real ainda não foi visto: o número da tentativa é lido de forma tolerante.
    private function retryNumberOf(array $event): ?int
    {
        $retry = $event['data']['retryNumber'] ?? null;

        return is_int($retry) && $retry >= 0 ? $retry : null;
    }

    private function stringOf(mixed $value, int $limit): ?string
    {
        return is_string($value) && $value !== '' && strlen($value) <= $limit ? $value : null;
    }

    private function finish(BillingWebhookEvent $inbox, WebhookEventStatus $status): WebhookEventStatus
    {
        return $this->events->finish($inbox, $status)->status;
    }

    private function idOf(array $event, string $object): ?string
    {
        return $this->stringOf($event['data'][$object]['id'] ?? null, self::ID_LIMIT);
    }
}
