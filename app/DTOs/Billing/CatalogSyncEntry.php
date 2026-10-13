<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

use App\Enums\CatalogSyncOutcome;

readonly class CatalogSyncEntry
{
    public function __construct(
        public string $externalId,
        public CatalogSyncOutcome $outcome,
    ) {}
}
