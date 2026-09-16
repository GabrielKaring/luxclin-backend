<?php

declare(strict_types=1);

namespace App\DTOs\Ml;

readonly class FeatureCompletenessData
{
    /**
     * @param  array<string, int>  $nullsByFeature  quantos nulos cada feature cobrada acumulou
     */
    public function __construct(
        public int $measuredClients,
        public int $skippedClients,
        public int $filledValues,
        public int $totalValues,
        public array $nullsByFeature = [],
    ) {}

    public function fraction(): ?float
    {
        if ($this->totalValues === 0) {
            return null;
        }

        return round($this->filledValues / $this->totalValues, 4);
    }

    public function isBelow(float $threshold): bool
    {
        $fraction = $this->fraction();

        return $fraction !== null && $fraction < $threshold;
    }
}
