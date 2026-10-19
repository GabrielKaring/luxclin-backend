<?php

declare(strict_types=1);

namespace App\DTOs\Ml;

use Carbon\CarbonImmutable;

readonly class PropensityCohortData
{
    /**
     * @param  array<string, int>  $clientsByProcedure  procedimento => clientes que já o realizaram
     */
    public function __construct(
        public CarbonImmutable $featureDate,
        public string $featureVersion,
        public int $sampleSize,
        public array $clientsByProcedure = [],
    ) {}
}
