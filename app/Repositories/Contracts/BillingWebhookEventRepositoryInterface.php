<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\PaymentProvider;
use App\Enums\WebhookEventStatus;
use App\Models\BillingWebhookEvent;
use Carbon\CarbonInterface;

interface BillingWebhookEventRepositoryInterface
{
    public function receive(PaymentProvider $provider, string $eventId, string $type, ?string $gatewayCheckoutId, array $payload): BillingWebhookEvent;

    public function finish(BillingWebhookEvent $event, WebhookEventStatus $status, ?string $error = null): BillingWebhookEvent;

    public function prunePayloadsReceivedBefore(CarbonInterface $cutoff): int;
}
