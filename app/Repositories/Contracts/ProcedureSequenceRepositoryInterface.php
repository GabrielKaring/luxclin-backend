<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use Carbon\CarbonImmutable;

interface ProcedureSequenceRepositoryInterface
{
    public function replaceForDate(string $clinicId, CarbonImmutable $featureDate, array $rows): void;
}
