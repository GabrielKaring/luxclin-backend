<?php

declare(strict_types=1);

namespace App\DTOs\Ml;

readonly class ProcedureSequenceItemData
{
    public function __construct(
        public string $procedureId,
        public string $procedureName,
        public int $patientsCount,
        public int $bandCount,
        public float $daysP25,
        public float $daysMedian,
        public float $daysP75,
        public ?int $minAge,
        public ?int $maxAge,
    ) {}
}
