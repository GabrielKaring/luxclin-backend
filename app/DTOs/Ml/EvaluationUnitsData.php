<?php

declare(strict_types=1);

namespace App\DTOs\Ml;

use Carbon\CarbonImmutable;

readonly class EvaluationUnitsData
{
    /**
     * @param  list<EvaluationUnitData>  $units
     */
    public function __construct(
        public CarbonImmutable $featureDate,
        public string $featureVersion,
        public int $horizonDays,
        public bool $suppressed,
        public array $units,
    ) {}
}
