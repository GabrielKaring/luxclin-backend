<?php

declare(strict_types=1);

namespace App\Services\Ml;

use App\Enums\AgeBand;
use App\Repositories\Contracts\FeatureSourceRepositoryInterface;
use App\Support\ProcedureSequenceTally;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use LogicException;

/**
 * Monta, por faixa etária e no geral da clínica, quem fez X e o que fez depois dentro do
 * horizonte. Lê um bloco de clientes por vez e soma as contagens num `ProcedureSequenceTally`,
 * para que a memória não cresça com a clínica. Devolve contagens brutas: suprimir coorte pequena
 * é decisão do serviço de ML.
 */
class ProcedureSequenceMaterializationService
{
    public const HORIZON_DAYS = 180;

    private const GENERAL = 'general';

    public function __construct(
        private readonly FeatureSourceRepositoryInterface $source,
    ) {}

    /**
     * Soma um bloco de clientes no tally. As contagens distintas só se somam certo entre blocos
     * disjuntos: a mesma paciente em dois blocos seria contada duas vezes.
     *
     * @param  Collection<int, object>  $clients  Bloco de clientes elegíveis, com `id` e `birth_date`.
     */
    public function accumulate(
        ProcedureSequenceTally $tally,
        string $clinicId,
        CarbonImmutable $featureDate,
        Collection $clients,
    ): void {
        $bands = $clients->mapWithKeys(fn (object $client): array => [
            $client->id => AgeBand::onDate($client->birth_date, $featureDate),
        ]);

        $clientIds = $bands->keys()->all();
        $observableUntil = $featureDate->subDays(self::HORIZON_DAYS)->toDateString();

        $observable = fn (object $row): bool => $bands->has($row->client_id)
            && CarbonImmutable::parse($row->first_done_at)->toDateString() <= $observableUntil;

        $transitions = $this->source
            ->procedureTransitions($clinicId, $featureDate, $clientIds, self::HORIZON_DAYS)
            ->filter($observable);

        $base = $this->source
            ->firstAppointmentTransitions($clinicId, $featureDate, $clientIds, self::HORIZON_DAYS)
            ->filter($observable);

        foreach ($this->scopes($bands) as $scope => $band) {
            $inScope = fn (object $row): bool => $scope === self::GENERAL
                || $bands->get($row->client_id) === $band;

            $tally->addScope($scope, $band);
            $this->accumulateScope($tally, $scope, $transitions->filter($inScope), $base->filter($inScope));
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rowsFrom(ProcedureSequenceTally $tally): array
    {
        $rows = [];

        foreach ($tally->scopes() as $scope => $band) {
            foreach ($tally->cohorts($scope) as $procedureId => $cohortSize) {
                $rows[] = [
                    'feature_version' => (string) config('ml.feature_version'),
                    'age_band' => $band?->value,
                    'procedure_id' => $procedureId,
                    'horizon_days' => self::HORIZON_DAYS,
                    'cohort_size' => $cohortSize,
                    'band_size' => $tally->bandSize($scope),
                    'next_procedures' => $this->nextProcedures($tally, $scope, $procedureId),
                ];
            }
        }

        return $rows;
    }

    /**
     * O geral sempre existe; cada faixa, só quando há ao menos uma paciente elegível nela. Quem não
     * tem faixa (sem data de nascimento) entra só no geral. A chave da faixa leva prefixo porque o
     * PHP transforma chave numérica de array em inteiro.
     *
     * @param  Collection<string, ?AgeBand>  $bands
     * @return array<string, ?AgeBand>
     */
    private function scopes(Collection $bands): array
    {
        $scopes = [self::GENERAL => null];

        foreach ($bands->filter()->unique(fn (AgeBand $band): int => $band->value) as $band) {
            $scopes['band:'.$band->value] = $band;
        }

        return $scopes;
    }

    /**
     * @param  Collection<int, object>  $transitions
     * @param  Collection<int, object>  $base
     */
    private function accumulateScope(
        ProcedureSequenceTally $tally,
        string $scope,
        Collection $transitions,
        Collection $base,
    ): void {
        $tally->addBase(
            $scope,
            $base->pluck('client_id')->unique()->count(),
            $base->whereNotNull('next_procedure_id')->countBy('next_procedure_id')->all(),
        );

        foreach ($transitions->groupBy('procedure_id') as $procedureId => $cohort) {
            $tally->addCohort($scope, (string) $procedureId, $cohort->pluck('client_id')->unique()->count());

            foreach ($cohort->whereNotNull('next_procedure_id') as $pair) {
                $tally->addPair($scope, (string) $procedureId, $pair->next_procedure_id, $pair->days_to_next);
            }
        }
    }

    /**
     * @return list<array<string, int|float|string>>
     */
    private function nextProcedures(ProcedureSequenceTally $tally, string $scope, string $procedureId): array
    {
        return collect($tally->nextDays($scope, $procedureId))
            ->map(function (array $histogram, string $nextId) use ($tally, $scope): array {
                ksort($histogram);
                $patients = array_sum($histogram);

                return [
                    'procedure_id' => $nextId,
                    'patients_count' => $patients,
                    'band_count' => $tally->bandCount($scope, $nextId),
                    'days_p25' => $this->percentile($histogram, $patients, 0.25),
                    'days_median' => $this->percentile($histogram, $patients, 0.5),
                    'days_p75' => $this->percentile($histogram, $patients, 0.75),
                ];
            })
            ->sortBy([['patients_count', 'desc'], ['procedure_id', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Interpolação linear entre os vizinhos, a mesma do `percentile_cont` do Postgres, lida do
     * histograma como se fosse a lista ordenada de dias. Só saem p25, mediana e p75: mínimo e
     * máximo apontam o intervalo de uma paciente específica mesmo em coorte grande.
     *
     * @param  array<int, int>  $histogram  dia → pacientes, em ordem crescente de dia
     */
    private function percentile(array $histogram, int $total, float $fraction): float
    {
        $position = $fraction * ($total - 1);
        $lower = (int) floor($position);
        $upper = (int) ceil($position);

        $lowerValue = $this->dayAt($histogram, $lower);
        $upperValue = $this->dayAt($histogram, $upper);

        return round($lowerValue + ($upperValue - $lowerValue) * ($position - $lower), 1);
    }

    /**
     * @param  array<int, int>  $histogram
     */
    private function dayAt(array $histogram, int $index): int
    {
        foreach ($histogram as $day => $count) {
            if ($index < $count) {
                return $day;
            }

            $index -= $count;
        }

        throw new LogicException('Posição além do total de pacientes do histograma.');
    }
}
