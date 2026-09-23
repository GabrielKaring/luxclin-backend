<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\AgeBand;
use App\Models\ProcedureSequence;
use Carbon\CarbonImmutable;

interface ProcedureSequenceRepositoryInterface
{
    public function findFor(
        string $clinicId,
        CarbonImmutable $featureDate,
        ?AgeBand $band,
        string $procedureId,
    ): ?ProcedureSequence;

    public function replaceForDate(string $clinicId, CarbonImmutable $featureDate, array $rows): void;
}
