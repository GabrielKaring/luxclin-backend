<?php

declare(strict_types=1);

namespace App\Services\Ml;

use App\DTOs\Ml\ProcedurePropensityData;
use App\DTOs\Ml\ProcedurePropensityItemData;
use App\Enums\AgeBand;
use App\Models\Procedure;
use App\Repositories\Contracts\FeatureSnapshotRepositoryInterface;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use Carbon\CarbonImmutable;

class ProcedurePropensityService
{
    private const SHARE_PRECISION = 4;

    public function __construct(
        private readonly FeatureSnapshotRepositoryInterface $snapshots,
        private readonly ProcedureRepositoryInterface $procedures,
    ) {}

    public function aggregate(
        string $clinicId,
        ?AgeBand $band = null,
        ?CarbonImmutable $featureDate = null,
    ): ?ProcedurePropensityData {
        $cohort = $this->snapshots->propensityCohort($clinicId, $band, $featureDate);

        if ($cohort === null || $cohort->sampleSize === 0) {
            return null;
        }

        $catalog = $this->procedures->findManyForClinic(
            $clinicId,
            array_keys($cohort->clientsByProcedure),
        );

        $items = $catalog
            ->map(fn (Procedure $procedure): ProcedurePropensityItemData => new ProcedurePropensityItemData(
                procedureId: $procedure->id,
                procedureName: $procedure->name,
                share: round(
                    $cohort->clientsByProcedure[$procedure->id] / $cohort->sampleSize,
                    self::SHARE_PRECISION,
                ),
                minAge: $procedure->min_age,
                maxAge: $procedure->max_age,
            ))
            ->sortByDesc('share')
            ->values()
            ->all();

        return new ProcedurePropensityData(
            ageBand: $band,
            featureDate: $cohort->featureDate,
            featureVersion: $cohort->featureVersion,
            sampleSize: $cohort->sampleSize,
            procedures: $items,
        );
    }
}
