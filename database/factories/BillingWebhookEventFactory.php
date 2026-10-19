<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PaymentProvider;
use App\Enums\WebhookEventStatus;
use App\Models\BillingWebhookEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

class BillingWebhookEventFactory extends Factory
{
    protected $model = BillingWebhookEvent::class;

    public function definition(): array
    {
        $eventId = 'log_'.fake()->unique()->bothify('????????????????????????');

        return [
            'provider' => PaymentProvider::AbacatePay,
            'event_id' => $eventId,
            'type' => 'subscription.completed',
            'status' => WebhookEventStatus::Processed,
            'gateway_checkout_id' => 'bill_'.fake()->bothify('????????????????????????'),
            'payload' => ['id' => $eventId, 'event' => 'subscription.completed', 'data' => []],
            'processed_at' => now(),
        ];
    }
}
