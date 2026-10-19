<?php

declare(strict_types=1);

namespace App\Services\Ml;

use App\Models\FeatureSnapshot;
use App\Repositories\Contracts\FeatureSnapshotRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class FeatureStoreQueryService
{
    public function __construct(
        private readonly FeatureSnapshotRepositoryInterface $snapshots,
    ) {}

    /**
     * @throws ModelNotFoundException
     */
    public function vigentSnapshot(
        string $clinicId,
        string $clientId,
        ?CarbonImmutable $featureDate = null,
    ): FeatureSnapshot {
        return $this->snapshots->vigentForClient($clinicId, $clientId, $featureDate)
            ?? throw new ModelNotFoundException;
    }
}
