<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Billing\GatewayPlanChangeService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RequestGatewayPlanChange implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public array $backoff = [60, 300, 900, 3600];

    public function __construct(
        public readonly string $clinicSubscriptionId,
    ) {}

    public function uniqueId(): string
    {
        return $this->clinicSubscriptionId;
    }

    public function handle(GatewayPlanChangeService $planChanges): void
    {
        $planChanges->request($this->clinicSubscriptionId);
    }

    public function failed(Throwable $e): void
    {
        app(GatewayPlanChangeService::class)->reportFailure($this->clinicSubscriptionId, $e);
    }
}
