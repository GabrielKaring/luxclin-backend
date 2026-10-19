<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\PaymentProvider;
use App\Enums\WebhookEventStatus;
use App\Models\BillingWebhookEvent;
use App\Repositories\Contracts\BillingWebhookEventRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

class BillingWebhookEventRepository implements BillingWebhookEventRepositoryInterface
{
    private const ERROR_LIMIT = 500;

    // A entrega concorrente do mesmo evento não estoura o índice único: as duas leem a mesma linha.
    public function receive(PaymentProvider $provider, string $eventId, string $type, ?string $gatewayCheckoutId, array $payload): BillingWebhookEvent
    {
        $now = now();

        BillingWebhookEvent::query()->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'provider' => $provider->value,
            'event_id' => $eventId,
            'type' => $type,
            'status' => WebhookEventStatus::Received->value,
            'gateway_checkout_id' => $gatewayCheckoutId,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return BillingWebhookEvent::query()
            ->where('provider', $provider)
            ->where('event_id', $eventId)
            ->firstOrFail();
    }

    public function finish(BillingWebhookEvent $event, WebhookEventStatus $status, ?string $error = null): BillingWebhookEvent
    {
        $event->update([
            'status' => $status,
            'error' => $error === null ? null : Str::limit($error, self::ERROR_LIMIT - 3),
            'processed_at' => now(),
        ]);

        return $event;
    }

    public function prunePayloadsReceivedBefore(CarbonInterface $cutoff): int
    {
        return BillingWebhookEvent::query()
            ->whereNotNull('payload')
            ->where('created_at', '<', $cutoff)
            ->update(['payload' => null]);
    }
}
