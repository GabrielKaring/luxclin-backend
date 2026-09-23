<?php

declare(strict_types=1);

namespace App\Services\Ml;

use App\Enums\AgeBand;
use App\Repositories\Contracts\FeatureSourceRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Monta, por faixa etária e no geral da clínica, quem fez X e o que fez depois dentro do
 * horizonte. Devolve contagens brutas: suprimir coorte pequena é decisão do serviço de ML.
 */
class ProcedureSequenceMaterializationService
{
    public const HORIZON_DAYS = 180;

    private const GENERAL = 'general';

    public function __construct(
        private readonly FeatureSourceRepositoryInterface $source,
    ) {}

    /**
     * @param  Collection<int, object>  $clients  Clientes elegíveis, com `id` e `birth_date`.
     * @return list<array<string, mixed>>
     */
    public function rowsFor(string $clinicId, CarbonImmutable $featureDate, Collection $clients): array
    {
        $bands = $clients->mapWithKeys(fn (object $client): array => [
            $client->id => AgeBand::onDate($client->birth_date, $featureDate),
        ]);

        $clientIds = $clients->pluck('id')->all();
        $observableUntil = $featureDate->subDays(self::HORIZON_DAYS)->toDateString();

        $observable = fn (object $row): bool => $bands->has($row->client_id)
            && CarbonImmutable::parse($row->first_done_at)->toDateString() <= $observableUntil;

        $transitions = $this->source
            ->procedureTransitions($clinicId, $featureDate, $clientIds, self::HORIZON_DAYS)
            ->filter($observable);

        $base = $this->source
            ->firstAppointmentTransitions($clinicId, $featureDate, $clientIds, self::HORIZON_DAYS)
            ->filter($observable);

        $rows = [];

        foreach ($this->scopes($bands) as $scope => $band) {
            $inScope = fn (object $row): bool => $scope === self::GENERAL
                || $bands->get($row->client_id) === $band;

            $rows = [
                ...$rows,
                ...$this->rowsForScope($band, $transitions->filter($inScope), $base->filter($inScope)),
            ];
        }

        return $rows;
    }

    /**
     * O geral sempre existe; cada faixa, só quando há ao menos uma paciente elegível nela. Quem não
     * tem faixa (sem data de nascimento) entra só no geral.
     *
     * @param  Collection<string, ?AgeBand>  $bands
     * @return array<string, ?AgeBand>
     */
    private function scopes(Collection $bands): array
    {
        $scopes = [self::GENERAL => null];

        foreach ($bands->filter()->unique(fn (AgeBand $band): int => $band->value) as $band) {
            $scopes[(string) $band->value] = $band;
        }

        return $scopes;
    }

    /**
     * @param  Collection<int, object>  $transitions
     * @param  Collection<int, object>  $base
     * @return list<array<string, mixed>>
     */
    private function rowsForScope(?AgeBand $band, Collection $transitions, Collection $base): array
    {
        $bandSize = $base->pluck('client_id')->unique()->count();

        $bandCounts = $base
            ->whereNotNull('next_procedure_id')
            ->countBy('next_procedure_id');

        return $transitions
            ->groupBy('procedure_id')
            ->map(fn (Collection $cohort, string $procedureId): array => [
                'feature_version' => (string) config('ml.feature_version'),
                'age_band' => $band?->value,
                'procedure_id' => $procedureId,
                'horizon_days' => self::HORIZON_DAYS,
                'cohort_size' => $cohort->pluck('client_id')->unique()->count(),
                'band_size' => $bandSize,
                'next_procedures' => $this->nextProcedures($cohort, $bandCounts),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, object>  $cohort
     * @param  Collection<string, int>  $bandCounts
     * @return list<array<string, int|float|string>>
     */
    private function nextProcedures(Collection $cohort, Collection $bandCounts): array
    {
        return $cohort
            ->whereNotNull('next_procedure_id')
            ->groupBy('next_procedure_id')
            ->map(function (Collection $pairs, string $nextId) use ($bandCounts): array {
                $days = $pairs->pluck('days_to_next')->sort()->values()->all();

                return [
                    'procedure_id' => $nextId,
                    'patients_count' => $pairs->count(),
                    'band_count' => (int) $bandCounts->get($nextId, 0),
                    'days_p25' => $this->percentile($days, 0.25),
                    'days_median' => $this->percentile($days, 0.5),
                    'days_p75' => $this->percentile($days, 0.75),
                ];
            })
            ->sortBy([['patients_count', 'desc'], ['procedure_id', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Interpolação linear entre os vizinhos, a mesma do `percentile_cont` do Postgres. Só saem
     * p25, mediana e p75: mínimo e máximo apontam o intervalo de uma paciente específica mesmo
     * em coorte grande.
     *
     * @param  list<int>  $sorted
     */
    private function percentile(array $sorted, float $fraction): float
    {
        $position = $fraction * (count($sorted) - 1);
        $lower = (int) floor($position);
        $upper = (int) ceil($position);

        $value = $sorted[$lower] + ($sorted[$upper] - $sorted[$lower]) * ($position - $lower);

        return round($value, 1);
    }
}
