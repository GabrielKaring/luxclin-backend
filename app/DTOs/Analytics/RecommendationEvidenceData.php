<?php

declare(strict_types=1);

namespace App\DTOs\Analytics;

readonly class RecommendationEvidenceData
{
    public function __construct(
        public float $sharePercent,
        public int $sampleSize,
        public string $summary,
    ) {}
}
