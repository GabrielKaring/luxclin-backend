<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\ConflictBlockedOperation;
use App\Enums\ResourceConflictKind;
use App\Repositories\Contracts\ConflictBlockedEventRepositoryInterface;
use Carbon\CarbonInterface;
use RuntimeException;

/** Registro de recusas que falha em toda escrita; não reproduz a transação abortada de um insert real. */
final class FailingConflictBlockedEventRepository implements ConflictBlockedEventRepositoryInterface
{
    public function record(
        string $clinicId,
        ?string $actorId,
        ConflictBlockedOperation $operation,
        ResourceConflictKind $kind,
        ?string $resourceId,
        CarbonInterface $requestedStartsAt,
    ): void {
        throw new RuntimeException('conflict_blocked_events indisponível');
    }

    public function countDistinctBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until): int
    {
        throw new RuntimeException('conflict_blocked_events indisponível');
    }
}
