<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\DTOs\Ml\PropensityCohortData;
use App\Enums\AgeBand;
use App\Enums\FeatureName;
use App\Models\FeatureSnapshot;
use App\Repositories\Contracts\FeatureSnapshotRepositoryInterface;
use App\Support\ProcedureFeatureKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

class FeatureSnapshotRepository implements FeatureSnapshotRepositoryInterface
{
    private const UPSERT_CHUNK = 1000;

    private const READ_PAGE = 1000;

    public function vigentForClient(
        string $clinicId,
        string $clientId,
        ?CarbonImmutable $featureDate = null,
    ): ?FeatureSnapshot {
        return FeatureSnapshot::query()
            ->where('clinic_id', $clinicId)
            ->where('client_id', $clientId)
            ->when(
                $featureDate !== null,
                fn (Builder $query): Builder => $query->where('feature_date', '<=', $featureDate->toDateString()),
            )
            ->orderByDesc('feature_date')
            ->first();
    }

    public function propensityCohort(
        string $clinicId,
        ?AgeBand $band = null,
        ?CarbonImmutable $featureDate = null,
    ): ?PropensityCohortData {
        $vigent = $this->vigentDate($clinicId, $featureDate);

        if ($vigent === null) {
            return null;
        }

        return new PropensityCohortData(
            featureDate: $vigent,
            featureVersion: (string) $this->versionOn($clinicId, $vigent),
            sampleSize: $this->onDateQuery($clinicId, $vigent)
                ->when($band !== null, fn (Builder $query): Builder => $query->whereRaw(
                    $this->ageBandExpression().' = ?',
                    [$band->value],
                ))
                ->count(),
            clientsByProcedure: $this->clientsByProcedure($clinicId, $vigent->toDateString(), $band),
        );
    }

    public function vigentDate(string $clinicId, ?CarbonImmutable $featureDate = null): ?CarbonImmutable
    {
        $date = FeatureSnapshot::query()
            ->where('clinic_id', $clinicId)
            ->when(
                $featureDate !== null,
                fn (Builder $query): Builder => $query->where('feature_date', '<=', $featureDate->toDateString()),
            )
            ->max('feature_date');

        return $date === null ? null : CarbonImmutable::parse($date)->startOfDay();
    }

    public function versionOn(string $clinicId, CarbonImmutable $featureDate): ?string
    {
        $version = $this->onDateQuery($clinicId, $featureDate)
            ->orderByDesc('updated_at')
            ->value('feature_version');

        return $version === null ? null : (string) $version;
    }

    public function onDate(string $clinicId, CarbonImmutable $featureDate): LazyCollection
    {
        return $this->onDateQuery($clinicId, $featureDate)->lazyById(self::READ_PAGE);
    }

    private function onDateQuery(string $clinicId, CarbonImmutable $featureDate): Builder
    {
        return FeatureSnapshot::query()
            ->where('clinic_id', $clinicId)
            ->where('feature_date', $featureDate->toDateString());
    }

    private function clientsByProcedure(string $clinicId, string $vigentDate, ?AgeBand $band): array
    {
        $bandFilter = $band === null ? '' : 'and '.$this->ageBandExpression().' = ?';

        $bindings = [$clinicId, $vigentDate, ProcedureFeatureKey::countKeyPattern()];

        if ($band !== null) {
            $bindings[] = $band->value;
        }

        $rows = DB::select(
            <<<SQL
            select feature.key as feature_key, count(*) as clients
            from ml_feature_snapshots
            cross join lateral jsonb_each_text(feature_values) as feature(key, value)
            where clinic_id = ?
              and feature_date = ?
              and feature.key like ?
              {$bandFilter}
              and feature.value::numeric > 0
            group by feature.key
            SQL,
            $bindings,
        );

        $counts = [];

        foreach ($rows as $row) {
            $procedureId = ProcedureFeatureKey::procedureIdFromCount($row->feature_key);

            if ($procedureId !== null) {
                $counts[$procedureId] = (int) $row->clients;
            }
        }

        return $counts;
    }

    private function ageBandExpression(): string
    {
        return sprintf("(feature_values->>'%s')::numeric", FeatureName::AgeBandYears->value);
    }

    /**
     * @return int Linhas removidas.
     */
    public function purgeForClient(string $clinicId, string $clientId): int
    {
        return FeatureSnapshot::query()
            ->where('clinic_id', $clinicId)
            ->where('client_id', $clientId)
            ->delete();
    }

    public function upsertForDate(string $clinicId, CarbonImmutable $featureDate, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $date = $featureDate->toDateString();

        $deduplicated = [];

        foreach ($rows as $row) {
            $deduplicated[$row['client_id']] = $row;
        }

        $values = array_map(fn (array $row): array => [
            'clinic_id' => $clinicId,
            'client_id' => $row['client_id'],
            'feature_date' => $date,
            'feature_version' => $row['feature_version'],
            'history_days' => $row['history_days'],
            'feature_values' => json_encode($row['feature_values'], JSON_THROW_ON_ERROR),
        ], array_values($deduplicated));

        DB::transaction(function () use ($values): void {
            foreach (array_chunk($values, self::UPSERT_CHUNK) as $chunk) {
                FeatureSnapshot::query()->upsert(
                    $chunk,
                    ['clinic_id', 'client_id', 'feature_date'],
                    ['feature_version', 'history_days', 'feature_values'],
                );
            }
        });
    }
}
