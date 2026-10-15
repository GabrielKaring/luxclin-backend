<?php

declare(strict_types=1);

namespace App\DTOs\Health;

use App\Enums\ComponentHealth;
use App\Enums\HealthStatus;

readonly class HealthReport
{
    /**
     * @param  array<string, ComponentHealth>  $services
     */
    public function __construct(
        public HealthStatus $status,
        public array $services,
    ) {}
}
