<?php

declare(strict_types=1);

namespace App\DTOs\Analytics;

readonly class ProcedureRecommendationData
{
    public function __construct(
        public string $procedureId,
        public string $procedureName,
        public float $propensityScore,
        public RecommendationEvidenceData $evidence,
    ) {}
}
