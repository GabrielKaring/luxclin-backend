<?php

declare(strict_types=1);

namespace App\Services\Ml;

use App\DTOs\Ml\FeatureCompletenessData;
use App\Enums\AgeBand;
use App\Enums\FeatureName;
use App\Repositories\Contracts\FeatureSnapshotRepositoryInterface;
use App\Repositories\Contracts\FeatureSourceRepositoryInterface;
use App\Repositories\Contracts\ProcedureSequenceRepositoryInterface;
use App\Support\ProcedureFeatureKey;
use App\Support\ProcedureSequenceTally;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

class FeatureMaterializationService
{
    private const CLIENTS_CHUNK = 1000;

    public function __construct(
        private readonly FeatureSourceRepositoryInterface $source,
        private readonly FeatureSnapshotRepositoryInterface $snapshots,
        private readonly ProcedureSequenceMaterializationService $sequences,
        private readonly ProcedureSequenceRepositoryInterface $sequenceStore,
        private readonly FeatureCompletenessService $completeness,
    ) {}

    /**
     * Monta, grava e mede um bloco de clientes por vez, somando as sequências do mesmo bloco, para
     * que a memória acompanhe o tamanho do bloco e não o da clínica. Snapshot e sequência saem da
     * mesma leitura de elegíveis, numa transação só: clínica que falhe no meio não fica com
     * snapshot nem sequência pela metade para a data.
     */
    public function materializeForClinic(
        string $clinicId,
        CarbonImmutable $featureDate,
        int $minHistoryDays,
    ): FeatureCompletenessData {
        return DB::transaction(function () use ($clinicId, $featureDate, $minHistoryDays): FeatureCompletenessData {
            $measure = FeatureCompletenessData::empty();
            $tally = new ProcedureSequenceTally;
            $yearlyWindowDays = $this->yearlyWindowDays();

            foreach ($this->source->eligibleClients($clinicId, $featureDate)->chunk(self::CLIENTS_CHUNK) as $chunk) {
                $clients = $chunk->collect()->values();
                $rows = $this->rowsFor($clinicId, $featureDate, $clients, $yearlyWindowDays);

                $this->snapshots->upsertForDate($clinicId, $featureDate, $rows);
                $measure = $measure->plus($this->completeness->measure($rows, $minHistoryDays));
                $this->sequences->accumulate($tally, $clinicId, $featureDate, $clients);
            }

            $this->sequenceStore->replaceForDate($clinicId, $featureDate, $this->sequences->rowsFrom($tally));

            return $measure;
        });
    }

    /**
     * @param  Collection<int, object>  $clients
     * @return list<array<string, mixed>>
     */
    private function rowsFor(
        string $clinicId,
        CarbonImmutable $featureDate,
        Collection $clients,
        int $yearlyWindowDays,
    ): array {
        $clientIds = $clients->pluck('id')->all();
        $lifetime = $this->source->appointmentAggregates($clinicId, $featureDate, $clientIds);
        $yearly = $this->source->appointmentAggregates($clinicId, $featureDate, $clientIds, $yearlyWindowDays);
        $procedures = $this->source->procedureHistory($clinicId, $featureDate, $clientIds)->groupBy('client_id');

        return $clients->map(fn (object $client): array => [
            'client_id' => $client->id,
            'feature_version' => (string) config('ml.feature_version'),
            'history_days' => $this->historyDays($client, $lifetime->get($client->id), $featureDate),
            'feature_values' => $this->valuesFor(
                $client,
                $lifetime->get($client->id),
                $yearly->get($client->id),
                $procedures->get($client->id) ?? collect(),
                $featureDate,
            ),
        ])->all();
    }

    private function yearlyWindowDays(): int
    {
        $windows = array_values(array_unique(array_map(
            fn (FeatureName $feature): ?int => $feature->windowDays(),
            [
                FeatureName::AppointmentsCount365d,
                FeatureName::AvgDaysBetweenAppointments365d,
                FeatureName::AvgTicket365d,
                FeatureName::Revenue365d,
            ],
        )));

        if (count($windows) !== 1 || $windows[0] === null) {
            throw new LogicException(
                'As features janeladas divergiram de janela e não cabem mais num agregado único.'
            );
        }

        return $windows[0];
    }

    private function historyDays(object $client, ?object $lifetime, CarbonImmutable $featureDate): int
    {
        $first = CarbonImmutable::parse($client->created_at);

        if ($lifetime?->first_starts_at !== null) {
            $firstAppointment = CarbonImmutable::parse($lifetime->first_starts_at);
            $first = $firstAppointment->lessThan($first) ? $firstAppointment : $first;
        }

        return $this->daysUntil($first, $featureDate);
    }

    /**
     * @param  Collection<int, object>  $procedures
     * @return array<string, float|null>
     */
    private function valuesFor(
        object $client,
        ?object $lifetime,
        ?object $yearly,
        Collection $procedures,
        CarbonImmutable $featureDate,
    ): array {
        $values = [
            FeatureName::AgeBandYears->value => $this->ageBand($client->birth_date, $featureDate),
            FeatureName::AppointmentsCountLifetime->value => (float) ($lifetime->appointments_count ?? 0),
            FeatureName::AppointmentsCount365d->value => (float) ($yearly->appointments_count ?? 0),
            FeatureName::CompletedAppointmentsCountLifetime->value => (float) ($lifetime->completed_count ?? 0),
            FeatureName::DaysSinceLastAppointment->value => $this->daysSinceLast($lifetime, $featureDate),
            FeatureName::AvgDaysBetweenAppointments365d->value => $this->avgDaysBetween($yearly),
            FeatureName::AvgTicket365d->value => $this->avgTicket($yearly),
            FeatureName::Revenue365d->value => round((float) ($yearly->completed_revenue ?? 0), 2),
            FeatureName::DistinctProceduresLifetime->value => (float) ($lifetime->distinct_procedures ?? 0),
        ];

        foreach ($procedures as $procedure) {
            $values[ProcedureFeatureKey::count($procedure->procedure_id)] = (float) $procedure->times_done;
            $values[ProcedureFeatureKey::daysSinceLast($procedure->procedure_id)] = (float) $this->daysUntil(
                CarbonImmutable::parse($procedure->last_done_at),
                $featureDate,
            );
        }

        return $values;
    }

    private function ageBand(?string $birthDate, CarbonImmutable $featureDate): ?float
    {
        $band = AgeBand::onDate($birthDate, $featureDate);

        return $band === null ? null : (float) $band->value;
    }

    private function daysSinceLast(?object $lifetime, CarbonImmutable $featureDate): ?float
    {
        if ($lifetime?->last_starts_at === null) {
            return null;
        }

        return (float) $this->daysUntil(CarbonImmutable::parse($lifetime->last_starts_at), $featureDate);
    }

    private function avgDaysBetween(?object $yearly): ?float
    {
        if ($yearly === null || $yearly->appointments_count < 2) {
            return null;
        }

        $first = CarbonImmutable::parse($yearly->first_starts_at);
        $last = CarbonImmutable::parse($yearly->last_starts_at);

        return round($first->diffInDays($last, true) / ($yearly->appointments_count - 1), 2);
    }

    private function avgTicket(?object $yearly): ?float
    {
        if ($yearly === null || $yearly->completed_count === 0) {
            return null;
        }

        return round((float) $yearly->completed_revenue / $yearly->completed_count, 2);
    }

    private function daysUntil(CarbonImmutable $moment, CarbonImmutable $featureDate): int
    {
        return (int) $moment->startOfDay()->diffInDays($featureDate->startOfDay(), true);
    }
}
