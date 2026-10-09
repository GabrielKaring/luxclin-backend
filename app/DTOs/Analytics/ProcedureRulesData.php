<?php

declare(strict_types=1);

namespace App\DTOs\Analytics;

use App\Enums\AgeBand;
use Carbon\CarbonImmutable;

readonly class ProcedureRulesData
{
    /**
     * @param  list<NextProcedureRuleData>  $rules
     */
    public function __construct(
        public string $procedureId,
        public string $procedureName,
        public ?AgeBand $ageBand,
        public CarbonImmutable $featureDate,
        public string $featureVersion,
        public string $modelVersion,
        public int $horizonDays,
        public ?int $cohortSize,
        public bool $lowConfidence,
        public array $rules,
    ) {}
}
