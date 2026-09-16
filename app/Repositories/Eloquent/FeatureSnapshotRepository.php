<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\FeatureSnapshot;
use App\Repositories\Contracts\FeatureSnapshotRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class FeatureSnapshotRepository implements FeatureSnapshotRepositoryInterface
{
    private const UPSERT_CHUNK = 1000;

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
