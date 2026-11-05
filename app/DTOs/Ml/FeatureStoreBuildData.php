<?php

declare(strict_types=1);

namespace App\DTOs\Ml;

use Carbon\CarbonImmutable;

readonly class FeatureStoreBuildData
{
    /**
     * @param  array<string, FeatureCompletenessData>  $outcomes  medida por clínica
     * @param  list<string>  $skippedClinicIds  clínicas puladas pelo `--stale-only`
     */
    public function __construct(
        public CarbonImmutable $featureDate,
        public float $threshold,
        public array $outcomes,
        public array $skippedClinicIds = [],
    ) {}

    public function clinicsCount(): int
    {
        return count($this->outcomes);
    }

    /**
     * @return list<string>
     */
    public function brokenClinicIds(): array
    {
        return array_values(array_keys(array_filter(
            $this->outcomes,
            fn (FeatureCompletenessData $measure): bool => $measure->isBelow($this->threshold),
        )));
    }
}
