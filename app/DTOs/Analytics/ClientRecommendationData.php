<?php

declare(strict_types=1);

namespace App\DTOs\Analytics;

use App\Enums\AgeBand;
use Carbon\CarbonImmutable;

readonly class ClientRecommendationData
{
    /**
     * @param  list<ProcedureRecommendationData>  $recommendations
     */
    public function __construct(
        public string $clientId,
        public CarbonImmutable $featureDate,
        public string $featureVersion,
        public string $modelVersion,
        public ?AgeBand $ageBand,
        public bool $missingAge,
        public bool $belowMinimumAge,
        public bool $lowConfidence,
        public array $recommendations,
    ) {}
}
