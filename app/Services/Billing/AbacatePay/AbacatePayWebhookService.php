<?php

declare(strict_types=1);

namespace App\Services\Billing\AbacatePay;

use App\DTOs\Billing\SyncHint;
use App\Enums\AbacatePayEvent;
use App\Enums\OperatorAlertType;
use App\Enums\PaymentProvider;
use App\Enums\WebhookEventStatus;
use App\Models\BillingWebhookEvent;
use App\Repositories\Contracts\BillingWebhookEventRepositoryInterface;
use App\Services\Billing\SubscriptionSynchronizer;
use App\Services\Observability\OperatorAlerter;
use App\Services\Observability\PiiScrubber;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class AbacatePayWebhookService
{
    private const ID_LIMIT = 100;

    private const REFUSAL_COUNTER = 'billing-webhook-refusals';

    private const REFUSAL_WINDOW_MINUTES = 15;

    private const REFUSAL_BURST = 5;

    public function __construct(
        private readonly BillingWebhookEventRepositoryInterface $events,
        private readonly SubscriptionSynchronizer $synchronizer,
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

        if ($checkoutId === null) {
            Log::warning('Webhook de pagamento sem o checkout no corpo: recusado.', [
                'event_id' => $event['id'],
                'type' => $event['event'],
            ]);

            return $this->finish($inbox, WebhookEventStatus::Rejected);
        }

        try {
            $outcome = match ($type) {
                AbacatePayEvent::SubscriptionCompleted => $this->synchronizer->sync($checkoutId, new SyncHint(
                    $this->idOf($event, 'subscription'),
                    $this->idOf($event, 'payment'),
                )),
                AbacatePayEvent::CheckoutCompleted => $this->synchronizer->sync($checkoutId),
            };
        } catch (Throwable $e) {
            $this->events->finish($inbox, WebhookEventStatus::Failed, PiiScrubber::text($e->getMessage()));

            throw $e;
        }

        return $this->finish($inbox, $outcome->webhookStatus());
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

    private function finish(BillingWebhookEvent $inbox, WebhookEventStatus $status): WebhookEventStatus
    {
        return $this->events->finish($inbox, $status)->status;
    }

    private function idOf(array $event, string $object): ?string
    {
        $id = $event['data'][$object]['id'] ?? null;

        return is_string($id) && $id !== '' && strlen($id) <= self::ID_LIMIT ? $id : null;
    }
}
