<?php

declare(strict_types=1);

namespace App\DTOs\Ml;

readonly class EvaluationUnitData
{
    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $outcomeProcedureIds
     */
    public function __construct(
        public string $unitId,
        public int $historyDays,
        public array $values,
        public array $outcomeProcedureIds,
    ) {}
}
