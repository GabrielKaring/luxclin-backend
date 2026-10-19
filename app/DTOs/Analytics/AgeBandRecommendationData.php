<?php

declare(strict_types=1);

namespace App\DTOs\Analytics;

use App\Enums\AgeBand;
use Carbon\CarbonImmutable;

readonly class AgeBandRecommendationData
{
    /**
     * @param  list<ProcedureRecommendationData>  $recommendations
     */
    public function __construct(
        public AgeBand $ageBand,
        public CarbonImmutable $featureDate,
        public string $featureVersion,
        public string $modelVersion,
        public bool $lowConfidence,
        public array $recommendations,
    ) {}
}
