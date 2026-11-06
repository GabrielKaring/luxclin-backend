<?php

declare(strict_types=1);

namespace App\DTOs\Analytics;

use App\Enums\AgeBand;
use App\Enums\NextProcedureWindowStatus;
use Carbon\CarbonImmutable;

readonly class NextProcedureSuggestionData
{
    public function __construct(
        public string $procedureId,
        public string $procedureName,
        public float $confidence,
        public ?float $lift,
        public CarbonImmutable $expectedFrom,
        public CarbonImmutable $expectedOn,
        public CarbonImmutable $expectedTo,
        public NextProcedureWindowStatus $windowStatus,
        public ?AgeBand $ageBand,
        public RecommendationEvidenceData $evidence,
    ) {}
}
