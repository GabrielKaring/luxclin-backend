<?php

declare(strict_types=1);

namespace App\DTOs\Analytics;

use App\Enums\AgeBand;
use Carbon\CarbonImmutable;

readonly class PatientNextProcedureData
{
    /**
     * @param  list<NextProcedureSuggestionData>  $suggestions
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
        public ?LastProcedureData $lastProcedure,
        public array $suggestions,
    ) {}
}
