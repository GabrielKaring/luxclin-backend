<?php

declare(strict_types=1);

namespace App\DTOs\Ml;

use App\Enums\AgeBand;
use Carbon\CarbonImmutable;

readonly class ProcedurePropensityData
{
    /**
     * @param  list<ProcedurePropensityItemData>  $procedures
     */
    public function __construct(
        public ?AgeBand $ageBand,
        public CarbonImmutable $featureDate,
        public string $featureVersion,
        public int $sampleSize,
        public array $procedures,
    ) {}
}
