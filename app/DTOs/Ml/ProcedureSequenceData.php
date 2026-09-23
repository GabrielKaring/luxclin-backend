<?php

declare(strict_types=1);

namespace App\DTOs\Ml;

use App\Enums\AgeBand;
use Carbon\CarbonImmutable;

readonly class ProcedureSequenceData
{
    /**
     * @param  list<ProcedureSequenceItemData>  $nextProcedures
     */
    public function __construct(
        public ?AgeBand $ageBand,
        public string $procedureId,
        public string $procedureName,
        public CarbonImmutable $featureDate,
        public string $featureVersion,
        public int $horizonDays,
        public int $cohortSize,
        public int $bandSize,
        public array $nextProcedures,
    ) {}
}
