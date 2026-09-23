<?php

declare(strict_types=1);

namespace App\Services\Ml;

use App\DTOs\Ml\ProcedureSequenceData;
use App\DTOs\Ml\ProcedureSequenceItemData;
use App\Enums\AgeBand;
use App\Models\Procedure;
use App\Repositories\Contracts\FeatureSnapshotRepositoryInterface;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Repositories\Contracts\ProcedureSequenceRepositoryInterface;
use Carbon\CarbonImmutable;

class ProcedureSequenceQueryService
{
    public function __construct(
        private readonly FeatureSnapshotRepositoryInterface $snapshots,
        private readonly ProcedureSequenceRepositoryInterface $sequences,
        private readonly ProcedureRepositoryInterface $procedures,
    ) {}

    /**
     * A data vigente é a do snapshot, e não a última em que o procedimento teve coorte: as duas
     * são gravadas na mesma transação, e cair para uma data anterior serviria uma coorte que a
     * materialização mais recente já descartou.
     */
    public function forProcedure(
        string $clinicId,
        string $procedureId,
        ?AgeBand $band = null,
        ?CarbonImmutable $featureDate = null,
    ): ?ProcedureSequenceData {
        $procedure = $this->procedures->findManyForClinic($clinicId, [$procedureId])->first();

        if ($procedure === null) {
            return null;
        }

        $vigentDate = $this->snapshots->vigentDate($clinicId, $featureDate);

        if ($vigentDate === null) {
            return null;
        }

        $sequence = $this->sequences->findFor($clinicId, $vigentDate, $band, $procedure->id);

        if ($sequence === null) {
            return null;
        }

        $catalog = $this->procedures
            ->findManyForClinic($clinicId, array_column($sequence->next_procedures, 'procedure_id'))
            ->keyBy('id');

        $next = [];

        foreach ($sequence->next_procedures as $transition) {
            $nextProcedure = $catalog->get($transition['procedure_id']);

            if (! $nextProcedure instanceof Procedure) {
                continue;
            }

            $next[] = new ProcedureSequenceItemData(
                procedureId: $nextProcedure->id,
                procedureName: $nextProcedure->name,
                patientsCount: (int) $transition['patients_count'],
                bandCount: (int) $transition['band_count'],
                daysP25: (float) $transition['days_p25'],
                daysMedian: (float) $transition['days_median'],
                daysP75: (float) $transition['days_p75'],
                minAge: $nextProcedure->min_age,
                maxAge: $nextProcedure->max_age,
            );
        }

        return new ProcedureSequenceData(
            ageBand: $band,
            procedureId: $procedure->id,
            procedureName: $procedure->name,
            featureDate: $vigentDate,
            featureVersion: $sequence->feature_version,
            horizonDays: $sequence->horizon_days,
            cohortSize: $sequence->cohort_size,
            bandSize: $sequence->band_size,
            nextProcedures: $next,
        );
    }
}
