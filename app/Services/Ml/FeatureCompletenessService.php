<?php

declare(strict_types=1);

namespace App\Services\Ml;

use App\DTOs\Ml\FeatureCompletenessData;
use App\Enums\FeatureName;

class FeatureCompletenessService
{
    /**
     * @param  list<array{history_days: int, feature_values: array<string, float|null>}>  $rows
     */
    public function measure(array $rows, int $minHistoryDays): FeatureCompletenessData
    {
        $charged = FeatureName::alwaysFilled();
        $measured = 0;
        $skipped = 0;
        $filled = 0;
        $nulls = [];

        foreach ($rows as $row) {
            if ($row['history_days'] < $minHistoryDays) {
                $skipped++;

                continue;
            }

            $measured++;

            foreach ($charged as $feature) {
                if (($row['feature_values'][$feature->value] ?? null) !== null) {
                    $filled++;

                    continue;
                }

                $nulls[$feature->value] = ($nulls[$feature->value] ?? 0) + 1;
            }
        }

        return new FeatureCompletenessData(
            measuredClients: $measured,
            skippedClients: $skipped,
            filledValues: $filled,
            totalValues: $measured * count($charged),
            nullsByFeature: $nulls,
        );
    }
}
