<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\ConflictBlockedOperation;
use App\Enums\ResourceConflictKind;
use Carbon\CarbonInterface;

interface ConflictBlockedEventRepositoryInterface
{
    public function record(
        string $clinicId,
        ?string $actorId,
        ConflictBlockedOperation $operation,
        ResourceConflictKind $kind,
        ?string $resourceId,
        CarbonInterface $requestedStartsAt,
    ): void;

    public function countDistinctBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until): int;
}
