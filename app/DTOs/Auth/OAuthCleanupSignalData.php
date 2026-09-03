<?php

declare(strict_types=1);

namespace App\DTOs\Auth;

use Carbon\CarbonImmutable;

readonly class OAuthCleanupSignalData
{
    public function __construct(
        public ?int $consecutiveFailures,
        public ?CarbonImmutable $failingSince,
    ) {}
}
