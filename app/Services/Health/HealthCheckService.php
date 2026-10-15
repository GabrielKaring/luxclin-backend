<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\DTOs\Health\HealthReport;
use App\Enums\ComponentHealth;
use App\Enums\HealthComponent;
use App\Enums\HealthStatus;

class HealthCheckService
{
    public function __construct(
        private readonly DatabaseProbe $database,
        private readonly RedisProbe $redis,
        private readonly StorageProbe $storage,
    ) {}

    public function check(): HealthReport
    {
        $reachable = [
            HealthComponent::Database->value => $this->database->isReachable(),
            HealthComponent::Redis->value => $this->redis->isReachable(),
            HealthComponent::Storage->value => $this->storage->isReachable(),
        ];

        $failing = array_map(
            HealthComponent::from(...),
            array_keys(array_filter($reachable, fn (bool $ok): bool => ! $ok)),
        );

        return new HealthReport(
            $this->status($failing),
            array_map(fn (bool $ok): ComponentHealth => $ok ? ComponentHealth::Ok : ComponentHealth::Error, $reachable),
        );
    }

    /**
     * @param  list<HealthComponent>  $failing
     */
    private function status(array $failing): HealthStatus
    {
        foreach ($failing as $component) {
            if ($component->takesApiDown()) {
                return HealthStatus::Unavailable;
            }
        }

        return $failing === [] ? HealthStatus::Ok : HealthStatus::Degraded;
    }
}
