<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\AgeBand;
use App\Models\ProcedureSequence;
use App\Repositories\Contracts\ProcedureSequenceRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ProcedureSequenceRepository implements ProcedureSequenceRepositoryInterface
{
    private const INSERT_CHUNK = 1000;

    public function findFor(
        string $clinicId,
        CarbonImmutable $featureDate,
        ?AgeBand $band,
        string $procedureId,
    ): ?ProcedureSequence {
        return ProcedureSequence::query()
            ->where('clinic_id', $clinicId)
            ->where('feature_date', $featureDate->toDateString())
            ->where('procedure_id', $procedureId)
            ->when(
                $band === null,
                fn (Builder $query): Builder => $query->whereNull('age_band'),
                fn (Builder $query): Builder => $query->where('age_band', $band->value),
            )
            ->first();
    }

    /**
     * Substitui, e não mescla: um procedimento que perdeu a coorte desde a última
     * materialização do mesmo dia não pode sobrar com a contagem antiga.
     */
    public function replaceForDate(string $clinicId, CarbonImmutable $featureDate, array $rows): void
    {
        $date = $featureDate->toDateString();
        $now = CarbonImmutable::now();
        $model = new ProcedureSequence;

        $values = array_map(fn (array $row): array => [
            'id' => $model->newUniqueId(),
            'clinic_id' => $clinicId,
            'feature_date' => $date,
            'feature_version' => $row['feature_version'],
            'age_band' => $row['age_band'],
            'procedure_id' => $row['procedure_id'],
            'horizon_days' => $row['horizon_days'],
            'cohort_size' => $row['cohort_size'],
            'band_size' => $row['band_size'],
            'next_procedures' => json_encode($row['next_procedures'], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ], $rows);

        DB::transaction(function () use ($clinicId, $date, $values): void {
            ProcedureSequence::query()
                ->where('clinic_id', $clinicId)
                ->where('feature_date', $date)
                ->delete();

            foreach (array_chunk($values, self::INSERT_CHUNK) as $chunk) {
                ProcedureSequence::query()->insert($chunk);
            }
        });
    }
}
