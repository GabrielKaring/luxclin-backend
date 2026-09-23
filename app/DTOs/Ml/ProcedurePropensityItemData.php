<?php

declare(strict_types=1);

namespace App\DTOs\Ml;

readonly class ProcedurePropensityItemData
{
    public function __construct(
        public string $procedureId,
        public string $procedureName,
        public float $share,
        public ?int $minAge,
        public ?int $maxAge,
    ) {}
}
