<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Billing\SubscriptionSynchronizer;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class CancelReplacedSubscription implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public array $backoff = [60, 300, 900, 3600];

    public function __construct(
        public readonly string $gatewaySubscriptionId,
    ) {}

    public function uniqueId(): string
    {
        return $this->gatewaySubscriptionId;
    }

    public function handle(SubscriptionSynchronizer $synchronizer): void
    {
        $synchronizer->cancelReplaced($this->gatewaySubscriptionId);
    }

    public function failed(Throwable $e): void
    {
        app(SubscriptionSynchronizer::class)->reportReplacedCancellationFailure($this->gatewaySubscriptionId, $e);
    }
}
