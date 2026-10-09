<?php

declare(strict_types=1);

namespace App\DTOs\Analytics;

readonly class NextProcedureRuleData
{
    public function __construct(
        public string $procedureId,
        public string $procedureName,
        public int $supportCount,
        public float $confidence,
        public ?float $lift,
        public float $daysP25,
        public float $daysMedian,
        public float $daysP75,
        public RecommendationEvidenceData $evidence,
    ) {}
}
