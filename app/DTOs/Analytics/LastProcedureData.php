<?php

declare(strict_types=1);

namespace App\DTOs\Analytics;

readonly class LastProcedureData
{
    public function __construct(
        public string $procedureId,
        public ?string $procedureName,
        public int $daysSince,
    ) {}
}
