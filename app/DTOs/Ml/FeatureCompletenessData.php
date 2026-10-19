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

    public static function empty(): self
    {
        return new self(measuredClients: 0, skippedClients: 0, filledValues: 0, totalValues: 0);
    }

    /**
     * Soma a medida de outro bloco de clientes da mesma clínica. Como os blocos são disjuntos,
     * a soma dá a mesma medida que o conjunto inteiro daria de uma vez.
     */
    public function plus(self $other): self
    {
        $nulls = $this->nullsByFeature;

        foreach ($other->nullsByFeature as $feature => $count) {
            $nulls[$feature] = ($nulls[$feature] ?? 0) + $count;
        }

        return new self(
            measuredClients: $this->measuredClients + $other->measuredClients,
            skippedClients: $this->skippedClients + $other->skippedClients,
            filledValues: $this->filledValues + $other->filledValues,
            totalValues: $this->totalValues + $other->totalValues,
            nullsByFeature: $nulls,
        );
    }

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
