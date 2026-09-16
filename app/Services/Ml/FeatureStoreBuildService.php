<?php

declare(strict_types=1);

namespace App\Services\Ml;

use App\DTOs\Ml\FeatureCompletenessData;
use App\DTOs\Ml\FeatureStoreBuildData;
use App\Exceptions\ClinicNotFoundException;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class FeatureStoreBuildService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly FeatureMaterializationService $materialization,
        private readonly FeatureCompletenessService $completeness,
    ) {}

    public function buildForDate(CarbonImmutable $featureDate, ?string $clinicId = null): FeatureStoreBuildData
    {
        $threshold = (float) config('ml.min_completeness');
        $minHistoryDays = (int) config('ml.min_history_days');
        $outcomes = [];

        foreach ($this->resolveClinics($clinicId) as $id) {
            $measure = $this->completeness->measure(
                $this->materialization->materializeForClinic($id, $featureDate),
                $minHistoryDays,
            );

            $outcomes[$id] = $measure;

            $this->report($id, $featureDate, $measure, $threshold);
        }

        return new FeatureStoreBuildData($featureDate, $threshold, $outcomes);
    }

    /**
     * @return list<string>
     */
    private function resolveClinics(?string $clinicId): array
    {
        if ($clinicId === null) {
            return $this->clinics->activeIds();
        }

        if (! Str::isUuid($clinicId) || ! $this->clinics->exists($clinicId)) {
            throw ClinicNotFoundException::withId($clinicId);
        }

        return [$clinicId];
    }

    private function report(
        string $clinicId,
        CarbonImmutable $featureDate,
        FeatureCompletenessData $measure,
        float $threshold,
    ): void {
        $context = [
            'clinic_id' => $clinicId,
            'feature_date' => $featureDate->toDateString(),
            'feature_version' => config('ml.feature_version'),
            'measured_clients' => $measure->measuredClients,
            'skipped_clients' => $measure->skippedClients,
            'completeness' => $measure->fraction(),
            'min_completeness' => $threshold,
        ];

        if (! $measure->isBelow($threshold)) {
            Log::info('Feature store materializada.', $context);

            return;
        }

        Log::warning('Completude da feature store abaixo do mínimo.', [
            ...$context,
            'nulls_by_feature' => $measure->nullsByFeature,
        ]);
    }
}
