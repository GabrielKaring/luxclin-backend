<?php

declare(strict_types=1);

namespace App\Services\Ml;

use App\DTOs\Ml\EvaluationUnitData;
use App\DTOs\Ml\EvaluationUnitsData;
use App\Models\FeatureSnapshot;
use App\Repositories\Contracts\FeatureSnapshotRepositoryInterface;
use App\Repositories\Contracts\FeatureSourceRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Cada unidade é uma paciente com snapshot na data de corte, histórico concluído até ela e retorno
 * concluído dentro do horizonte. As features são as do snapshot persistido, nunca recalculadas, e
 * o desfecho são os procedimentos do primeiro dia de retorno. A identidade sai trocada por um id
 * aleatório a cada resposta, e a ordem, embaralhada, para que nada ligue duas respostas entre si.
 */
class EvaluationUnitsService
{
    private const CLIENTS_CHUNK = 1000;

    public function __construct(
        private readonly FeatureSnapshotRepositoryInterface $snapshots,
        private readonly FeatureSourceRepositoryInterface $source,
    ) {}

    /**
     * @throws ModelNotFoundException
     */
    public function forDate(string $clinicId, CarbonImmutable $featureDate): EvaluationUnitsData
    {
        $featureVersion = $this->snapshots->versionOn($clinicId, $featureDate)
            ?? throw new ModelNotFoundException;

        $horizonDays = ProcedureSequenceMaterializationService::HORIZON_DAYS;
        $units = [];

        foreach ($this->snapshots->onDate($clinicId, $featureDate)->chunk(self::CLIENTS_CHUNK) as $chunk) {
            array_push($units, ...$this->unitsOf($clinicId, $featureDate, $chunk->collect(), $horizonDays));
        }

        $suppressed = $units !== [] && count($units) < (int) config('ml.evaluation_min_units');

        return new EvaluationUnitsData(
            featureDate: $featureDate,
            featureVersion: $featureVersion,
            horizonDays: $horizonDays,
            suppressed: $suppressed,
            units: $suppressed ? [] : Arr::shuffle($units),
        );
    }

    /**
     * @param  Collection<int, FeatureSnapshot>  $snapshots
     * @return list<EvaluationUnitData>
     */
    private function unitsOf(
        string $clinicId,
        CarbonImmutable $featureDate,
        Collection $snapshots,
        int $horizonDays,
    ): array {
        $outcomes = $this->source
            ->firstReturnProcedures($clinicId, $featureDate, $snapshots->pluck('client_id')->all(), $horizonDays)
            ->groupBy('client_id');

        $units = [];

        foreach ($snapshots as $snapshot) {
            $procedureIds = $outcomes->get($snapshot->client_id);

            if ($procedureIds === null) {
                continue;
            }

            $units[] = new EvaluationUnitData(
                unitId: (string) Str::uuid(),
                historyDays: $snapshot->history_days,
                values: $snapshot->feature_values ?? [],
                outcomeProcedureIds: $procedureIds->pluck('procedure_id')->values()->all(),
            );
        }

        return $units;
    }
}
