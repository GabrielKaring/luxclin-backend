<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ConflictBlockedOperation;
use App\Enums\ResourceConflictKind;
use App\Models\ConflictBlockedEvent;
use App\Repositories\Contracts\ConflictBlockedEventRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class ConflictBlockedEventRepository implements ConflictBlockedEventRepositoryInterface
{
    public function record(
        string $clinicId,
        ?string $actorId,
        ConflictBlockedOperation $operation,
        ResourceConflictKind $kind,
        ?string $resourceId,
        CarbonInterface $requestedStartsAt,
    ): void {
        ConflictBlockedEvent::query()->create([
            'clinic_id' => $clinicId,
            'actor_id' => $actorId,
            'operation' => $operation,
            'kind' => $kind,
            'resource_id' => $resourceId,
            'requested_starts_at' => $requestedStartsAt,
        ]);
    }

    // A mesma pessoa insistindo no mesmo recurso e horário conta uma vez; o DISTINCT trata nulos como iguais.
    public function countDistinctBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until): int
    {
        $attempts = ConflictBlockedEvent::query()
            ->where('clinic_id', $clinicId)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $until)
            ->toBase()
            ->select(['actor_id', 'kind', 'resource_id', 'requested_starts_at'])
            ->distinct();

        return DB::query()->fromSub($attempts, 'attempts')->count();
    }
}
